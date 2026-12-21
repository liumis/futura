<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OriginCountry;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Carbon;

final class SalesMapReportBuilder
{
    public const METRIC_AVG_METERS = 'avg_meters';

    public const METRIC_PER_MILLION = 'per_million';

    public static function normalizeMetric(mixed $metric): string
    {
        return (string) $metric === self::METRIC_PER_MILLION
            ? self::METRIC_PER_MILLION
            : self::METRIC_AVG_METERS;
    }

    /**
     * @return array{
     *     metric: string,
     *     metric_label: string,
     *     title: string,
     *     period_label: string,
     *     from: ?string,
     *     until: ?string,
     *     months: int,
     *     orders: int,
     *     countries: list<array{
     *         name: string,
     *         iso_code: ?string,
     *         population: ?int,
     *         meters: float,
     *         avg_meters: float,
     *         per_million: ?float,
     *         value: ?float,
     *         orders: int,
     *         customers: int
     *     }>,
     *     unmatched: list<array{name: string, meters: float, orders: int}>,
     *     grand_meters: float,
     *     grand_avg_meters: float
     * }
     */
    public static function build(mixed $from = null, mixed $until = null, mixed $metric = self::METRIC_AVG_METERS): array
    {
        $metric = self::normalizeMetric($metric);
        $fromDate = self::dateLabel($from);
        $untilDate = self::dateLabel($until);
        $months = self::monthCount($fromDate, $untilDate);

        $countries = OriginCountry::query()
            ->orderBy('name')
            ->get()
            ->keyBy(fn (OriginCountry $country): string => mb_strtolower(trim((string) $country->name)));

        $orders = SalesReportBuilder::ordersQuery($fromDate, $untilDate)->get();

        /** @var array<string, array{name: string, iso_code: ?string, population: ?int, meters: float, orders: int, customer_ids: array<int, true>}> $totals */
        $totals = [];
        /** @var array<string, array{name: string, meters: float, orders: int}> $unmatched */
        $unmatched = [];
        $grandMeters = 0.0;

        foreach ($orders as $order) {
            if (! $order instanceof Order) {
                continue;
            }

            $meters = self::orderMeters($order);
            if ($meters <= 0) {
                continue;
            }

            $grandMeters += $meters;
            $user = $order->user;
            $rawCountry = OrdersChartReportBuilder::customerCountry($user instanceof User ? $user : null);
            $normalized = ContactCountryResolver::normalize($rawCountry) ?? $rawCountry;
            $country = $countries->get(mb_strtolower(trim($normalized)));

            if (! $country instanceof OriginCountry) {
                $key = $normalized !== '' ? $normalized : 'Unknown';
                if (! isset($unmatched[$key])) {
                    $unmatched[$key] = [
                        'name' => $key,
                        'meters' => 0.0,
                        'orders' => 0,
                    ];
                }
                $unmatched[$key]['meters'] += $meters;
                $unmatched[$key]['orders']++;

                continue;
            }

            $key = (string) $country->name;
            if (! isset($totals[$key])) {
                $totals[$key] = [
                    'name' => $key,
                    'iso_code' => filled($country->iso_code) ? strtoupper((string) $country->iso_code) : null,
                    'population' => $country->population !== null ? (int) $country->population : null,
                    'meters' => 0.0,
                    'orders' => 0,
                    'customer_ids' => [],
                ];
            }

            $totals[$key]['meters'] += $meters;
            $totals[$key]['orders']++;
            $customerId = (int) ($order->user_id ?? 0);
            if ($customerId > 0) {
                $totals[$key]['customer_ids'][$customerId] = true;
            }
        }

        $rows = [];
        foreach ($totals as $row) {
            $avg = round($row['meters'] / $months, 2);
            $perMillion = self::perMillion($avg, $row['population']);
            $rows[] = [
                'name' => $row['name'],
                'iso_code' => $row['iso_code'],
                'population' => $row['population'],
                'meters' => round($row['meters'], 2),
                'avg_meters' => $avg,
                'per_million' => $perMillion,
                'value' => $metric === self::METRIC_PER_MILLION ? $perMillion : $avg,
                'orders' => $row['orders'],
                'customers' => count($row['customer_ids']),
            ];
        }

        usort($rows, function (array $left, array $right): int {
            return ($right['value'] ?? -1) <=> ($left['value'] ?? -1)
                ?: strcasecmp($left['name'], $right['name']);
        });

        $unmatchedRows = array_values($unmatched);
        usort($unmatchedRows, fn (array $left, array $right): int => $right['meters'] <=> $left['meters']);

        return [
            'metric' => $metric,
            'metric_label' => $metric === self::METRIC_PER_MILLION
                ? 'Average / population (millions)'
                : 'Average meters / month',
            'title' => 'Sales map',
            'period_label' => self::periodLabel($fromDate, $untilDate, $months),
            'from' => $fromDate,
            'until' => $untilDate,
            'months' => $months,
            'orders' => $orders->count(),
            'countries' => $rows,
            'unmatched' => $unmatchedRows,
            'grand_meters' => round($grandMeters, 2),
            'grand_avg_meters' => round($grandMeters / $months, 2),
        ];
    }

    public static function formatValue(?float $value, string $metric): string
    {
        if ($value === null) {
            return '—';
        }

        $formatted = number_format($value, 2, '.', ' ');

        return self::normalizeMetric($metric) === self::METRIC_PER_MILLION
            ? $formatted.' m / mln'
            : $formatted.' m';
    }

    public static function formatPerMillion(?float $value): string
    {
        if ($value === null) {
            return '—';
        }

        return number_format($value, 2, '.', ' ').' m / mln';
    }

    private static function perMillion(float $avgMeters, ?int $population): ?float
    {
        if ($population === null || $population <= 0) {
            return null;
        }

        return round($avgMeters / ($population / 1_000_000), 2);
    }

    private static function orderMeters(Order $order): float
    {
        $order->loadMissing(['orderItems.product']);
        $meters = 0.0;

        foreach ($order->orderItems as $item) {
            $product = $item->product;
            if (! $product instanceof Product || $product->isCatalog()) {
                continue;
            }

            $size = $product->name;
            if (! is_numeric($size)) {
                continue;
            }

            $meters += ((float) $size) * max(0, (int) $item->amount);
        }

        return round($meters, 2);
    }

    private static function monthCount(?string $from, ?string $until): int
    {
        if ($from === null || $until === null) {
            return 1;
        }

        $start = Carbon::parse($from)->startOfMonth();
        $end = Carbon::parse($until)->startOfMonth();
        if ($end->lt($start)) {
            return 1;
        }

        return ((int) $start->diffInMonths($end)) + 1;
    }

    private static function periodLabel(?string $from, ?string $until, int $months): string
    {
        if ($from === null && $until === null) {
            return 'All dates · '.$months.' month';
        }

        $label = trim(($from ?? '…').' – '.($until ?? '…'));

        return $label.' · '.$months.' month'.($months === 1 ? '' : 's');
    }

    private static function dateLabel(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
