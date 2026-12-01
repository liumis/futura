<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\Cargo;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class WarehouseOrderMailer
{
    /**
     * @param  array<string|int, int>  $amounts
     */
    public static function buildBody(Supplier $supplier, array $amounts): string
    {
        $supplier->loadMissing('mailTemplate');

        $templateText = trim((string) ($supplier->mailTemplate?->text ?? ''));
        $itemsList = self::formatItemsList($amounts);

        if ($templateText === '') {
            return $itemsList;
        }

        if ($itemsList === '') {
            return $templateText;
        }

        return $templateText."\n\n".$itemsList;
    }

    public static function preview(?int $supplierId, array $amounts): string
    {
        $supplier = Supplier::query()
            ->with('mailTemplate')
            ->find($supplierId);

        if ($supplier === null) {
            return 'No supplier selected.';
        }

        return self::buildBody($supplier, $amounts);
    }

    public static function send(Cargo $cargo, ?string $body = null): void
    {
        $cargo->loadMissing(['supplier.mailTemplate', 'cargoItems']);

        if ($cargo->supplier === null) {
            throw new \RuntimeException('No supplier selected for this warehouse order.');
        }

        $amounts = [];

        foreach ($cargo->cargoItems as $item) {
            if ($item->amount > 0) {
                $amounts[$item->product_id] = $item->amount;
            }
        }

        self::sendForSupplier($cargo->supplier, $amounts, $cargo->id, $body);
    }

    /**
     * @param  array<string|int, int>  $amounts
     */
    public static function sendForSupplier(Supplier $supplier, array $amounts, int $orderId, ?string $body = null): void
    {
        $supplier->loadMissing('mailTemplate');

        if (blank($supplier->email)) {
            throw new \RuntimeException('The selected supplier has no email address.');
        }

        $body = filled($body) ? trim($body) : self::buildBody($supplier, $amounts);

        SystemMail::ensureCanSend(SystemEmailType::WarehouseOrder);

        Mail::raw($body, function ($message) use ($supplier, $orderId): void {
            $message->to($supplier->email);

            self::applyFrom($message, $supplier);
            $message->subject(self::resolveSubject($supplier, $orderId));
        });

        Cargo::query()
            ->whereKey($orderId)
            ->update(['email_sent_at' => now()]);
    }

    private static function resolveSubject(Supplier $supplier, int $orderId): string
    {
        $subject = trim((string) ($supplier->mailTemplate?->subject ?? ''));

        if ($subject === '') {
            return 'Warehouse order #'.$orderId;
        }

        return str_replace('{order_id}', (string) $orderId, $subject);
    }

    private static function applyFrom(mixed $message, Supplier $supplier): void
    {
        $user = auth()->user() instanceof User ? auth()->user() : null;
        $userName = $user instanceof User
            ? (trim(implode(' ', array_filter([$user->name, $user->surname]))) ?: trim((string) ($user->email ?? '')))
            : '';
        $templateFromName = trim((string) ($supplier->mailTemplate?->from_name ?? ''));
        $fromName = $templateFromName !== '' && $userName !== ''
            ? $templateFromName.' | '.$userName
            : ($templateFromName !== '' ? $templateFromName : null);

        SystemMail::applyFrom($message, null, $fromName, $user);
    }

    /**
     * @param  array<string|int, int>  $amounts
     */
    public static function formatItemsList(array $amounts): string
    {
        $productIds = collect($amounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->keys()
            ->map(fn ($productId): int => (int) $productId)
            ->all();

        if ($productIds === []) {
            return '';
        }

        $products = Product::query()
            ->with(['productType', 'color.collection'])
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $rows = [];

        foreach ($amounts as $productId => $amount) {
            $amount = (int) $amount;

            if ($amount <= 0) {
                continue;
            }

            $product = $products->get((int) $productId);

            if ($product === null) {
                continue;
            }

            $code = self::itemCode($product);

            if ($product->isCatalog()) {
                $rows[] = [
                    sprintf(
                        '%s: %s',
                        $product->productType?->name ?? 'Catalog',
                        $product->name ?? '—',
                    ),
                    $code,
                    (string) $amount,
                ];

                continue;
            }

            $rows[] = [
                sprintf(
                    '%s: %s (%s)',
                    $product->color?->collection?->name ?? '—',
                    $product->color?->color_name ?? '—',
                    $product->color?->color_code ?? '—',
                ),
                $code,
                (string) $amount,
            ];
        }

        if ($rows === []) {
            return '';
        }

        return self::formatItemsTable($rows);
    }

    /**
     * Prefer Darbai_6 / Futura prekės kodas (alternative), then DSV, then internal product_code.
     */
    public static function itemCode(Product $product): string
    {
        foreach ([$product->alternative_code, $product->dsv_code, $product->product_code] as $code) {
            $value = trim((string) ($code ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '—';
    }

    /**
     * Plain-text table so the product code sits in its own column/cell.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $rows
     */
    private static function formatItemsTable(array $rows): string
    {
        $header = ['Item', 'Code', 'Qty'];
        $widths = [
            max(strlen($header[0]), ...array_map(fn (array $row): int => mb_strlen($row[0]), $rows)),
            max(strlen($header[1]), ...array_map(fn (array $row): int => mb_strlen($row[1]), $rows)),
            max(strlen($header[2]), ...array_map(fn (array $row): int => mb_strlen($row[2]), $rows)),
        ];

        $pad = static function (string $value, int $width): string {
            $padLen = max(0, $width - mb_strlen($value));

            return $value.str_repeat(' ', $padLen);
        };

        $line = static function (array $cols) use ($pad, $widths): string {
            return sprintf(
                '%s | %s | %s',
                $pad($cols[0], $widths[0]),
                $pad($cols[1], $widths[1]),
                $pad($cols[2], $widths[2]),
            );
        };

        $separator = sprintf(
            '%s-+-%s-+-%s',
            str_repeat('-', $widths[0]),
            str_repeat('-', $widths[1]),
            str_repeat('-', $widths[2]),
        );

        return implode("\n", [
            $line($header),
            $separator,
            ...array_map($line, $rows),
        ]);
    }
}
