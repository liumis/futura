<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Order;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;

class PackingReportPdfGenerator
{
    /**
     * @param  iterable<int, Order>  $orders
     * @param  array{
     *     from?: string|null,
     *     until?: string|null,
     *     package_label?: string,
     *     period_label?: string,
     *     audience?: string,
     *     audience_label?: string
     * }  $filters
     */
    public static function generate(iterable $orders, array $filters = []): string
    {
        return Pdf::loadView('pdf.packing-report', self::build($orders, $filters))
            ->setPaper('a4', 'landscape')
            ->output();
    }

    /**
     * @param  iterable<int, Order>  $orders
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function build(iterable $orders, array $filters = []): array
    {
        $audience = PackingReportDocumentGenerator::normalizeAudience($filters['audience'] ?? 'all');
        $audienceLabel = self::bilingualAudience(
            (string) ($filters['audience_label'] ?? PackingReportDocumentGenerator::audienceLabel($audience))
        );

        $rows = Collection::make($orders)
            ->map(function (Order $order): array {
                $order->loadMissing(['user', 'package', 'orderItems']);
                $stats = OrderPackageCalculator::calculate($order);
                $user = $order->user;

                return [
                    'id' => (string) $order->getKey(),
                    'date' => $order->order_date?->format('Y-m-d')
                        ?? $order->created_at?->format('Y-m-d')
                        ?? '—',
                    'customer' => filled($user?->company_name)
                        ? (string) $user->company_name
                        : ($user?->displayName() ?: '—'),
                    'audience' => self::bilingualAudience($user?->export ? 'Export' : 'Internal'),
                    'package' => $order->package?->name ?: 'Default',
                    'tracking' => filled($order->tracking_number) ? (string) $order->tracking_number : '—',
                    'items' => $stats['items'],
                    'packages' => $stats['packages'],
                    'palletes' => $stats['palletes'],
                    'netto' => number_format($stats['netto'], 3, '.', ''),
                    'brutto' => number_format($stats['brutto'], 3, '.', ''),
                    'plastic' => number_format($stats['plastic'], 3, '.', ''),
                    'cardboard_i' => number_format($stats['cardboard_i'], 3, '.', ''),
                    'cardboard_ii' => number_format($stats['cardboard_ii'], 3, '.', ''),
                    'wood' => number_format($stats['wood'], 3, '.', ''),
                    'netto_raw' => $stats['netto'],
                    'brutto_raw' => $stats['brutto'],
                    'plastic_raw' => $stats['plastic'],
                    'cardboard_i_raw' => $stats['cardboard_i'],
                    'cardboard_ii_raw' => $stats['cardboard_ii'],
                    'wood_raw' => $stats['wood'],
                ];
            })
            ->values();

        $periodLabel = filled($filters['period_label'] ?? null)
            ? (string) $filters['period_label']
            : 'All dates';
        $packageLabel = filled($filters['package_label'] ?? null)
            ? (string) $filters['package_label']
            : 'All package profiles';

        $labels = DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_PACKING_REPORT, [
            'title' => 'Pakavimo ataskaita',
            'order' => 'Užsakymas',
            'customer' => 'Klientas',
            'type' => 'Tipas',
            'package' => 'Pakuotė',
            'tracking' => 'Siuntos Nr.',
            'empty' => 'Šioje ataskaitoje pakavimo eilučių nėra.',
            'items' => 'Prekės',
            'packages' => 'Pakuotės',
            'pallets' => 'Padėklai',
            'plastic' => 'Plastikas',
            'cardboard_i' => 'Kartonas I',
            'cardboard_ii' => 'Kartonas II',
            'wood' => 'Mediena',
            'orders_unit' => 'užs.',
        ], [
            'title' => 'Packing report',
            'order' => 'Order',
            'customer' => 'Customer',
            'type' => 'Type',
            'package' => 'Package',
            'tracking' => 'Tracking',
            'empty' => 'No packing rows for this report.',
            'items' => 'Items',
            'packages' => 'Pkgs',
            'pallets' => 'Pallets',
            'plastic' => 'Plastic',
            'cardboard_i' => 'Card. I',
            'cardboard_ii' => 'Card. II',
            'wood' => 'Wood',
            'orders_unit' => 'order(s)',
        ]);

        return [
            'company' => CompanySetting::instance(),
            'title' => $labels['title'],
            't' => [
                ...PdfBilingual::common(),
                ...$labels,
                'netto' => 'Netto',
                'brutto' => 'Brutto',
            ],
            'audienceLabel' => $audienceLabel,
            'periodLabel' => PdfBilingual::filterLabel($periodLabel),
            'packageLabel' => PdfBilingual::filterLabel($packageLabel),
            'lines' => $rows,
            'ordersCount' => $rows->count(),
            'itemsTotal' => (int) $rows->sum('items'),
            'packagesTotal' => (int) $rows->sum('packages'),
            'palletesTotal' => (int) $rows->sum('palletes'),
            'nettoTotal' => number_format((float) $rows->sum('netto_raw'), 3, '.', ''),
            'bruttoTotal' => number_format((float) $rows->sum('brutto_raw'), 3, '.', ''),
            'plasticTotal' => number_format((float) $rows->sum('plastic_raw'), 3, '.', ''),
            'cardboardITotal' => number_format((float) $rows->sum('cardboard_i_raw'), 3, '.', ''),
            'cardboardIITotal' => number_format((float) $rows->sum('cardboard_ii_raw'), 3, '.', ''),
            'woodTotal' => number_format((float) $rows->sum('wood_raw'), 3, '.', ''),
            'generatedAt' => now()->format('Y-m-d H:i:s'),
        ];
    }

    private static function bilingualAudience(string $label): string
    {
        $key = DocumentTemplate::KEY_PACKING_REPORT;

        return match ($label) {
            'Export' => PdfBilingual::pair(
                DocumentTemplate::text($key, 'audience_export_lt', [], 'Eksportas'),
                DocumentTemplate::text($key, 'audience_export_en', [], 'Export'),
            ),
            'Internal' => PdfBilingual::pair(
                DocumentTemplate::text($key, 'audience_internal_lt', [], 'Vidaus rinka'),
                DocumentTemplate::text($key, 'audience_internal_en', [], 'Internal'),
            ),
            'All customers' => PdfBilingual::pair(
                DocumentTemplate::text($key, 'audience_all_lt', [], 'Visi klientai'),
                DocumentTemplate::text($key, 'audience_all_en', [], 'All customers'),
            ),
            default => $label,
        };
    }
}
