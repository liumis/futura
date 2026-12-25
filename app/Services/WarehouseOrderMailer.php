<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\Cargo;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

class WarehouseOrderMailer
{
    /**
     * @param  array<string|int, int>  $amounts
     */
    public static function buildBody(Supplier $supplier, array $amounts, ?string $comment = null): string
    {
        $supplier->loadMissing('mailTemplate');

        $templateText = trim((string) ($supplier->mailTemplate?->text ?? ''));
        $itemsList = self::formatItemsList($amounts);
        $comment = trim((string) ($comment ?? ''));
        $commentBlock = $comment !== '' ? "Comment:\n".$comment : '';

        $parts = array_values(array_filter([
            $templateText,
            $itemsList,
            $commentBlock,
        ], fn (string $part): bool => trim($part) !== ''));

        return implode("\n\n", $parts);
    }

    public static function preview(?int $supplierId, array $amounts, ?string $comment = null): string
    {
        $supplier = Supplier::query()
            ->with('mailTemplate')
            ->find($supplierId);

        if ($supplier === null) {
            return 'No supplier selected.';
        }

        return self::buildBody($supplier, $amounts, $comment);
    }

    public static function send(Cargo $cargo, ?string $body = null): void
    {
        $cargo->loadMissing(['supplier.mailTemplate', 'cargoItems']);
        $supplier = $cargo->supplier;

        if (! $supplier instanceof Supplier) {
            throw new \RuntimeException('No supplier selected for this factory order.');
        }

        $amounts = [];

        foreach ($cargo->cargoItems as $item) {
            if ($item->amount > 0) {
                $amounts[$item->product_id] = $item->amount;
            }
        }

        self::sendForSupplier(
            $supplier,
            $amounts,
            $cargo->id,
            filled($body) ? $body : self::buildBody(
                $supplier,
                $amounts,
                filled($cargo->comment) ? (string) $cargo->comment : null,
            ),
        );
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
            return 'Factory order #'.$orderId;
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
     * @param  array<string|int, string|null>  $notes  Line comments keyed by product id
     */
    public static function formatItemsList(array $amounts, array $notes = []): string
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

        $includeComments = false;
        foreach ($productIds as $productId) {
            $note = trim((string) ($notes[$productId] ?? $notes[(string) $productId] ?? ''));
            if ($note !== '') {
                $includeComments = true;
                break;
            }
        }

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
            $note = trim((string) ($notes[$productId] ?? $notes[(string) $productId] ?? ''));

            if ($product->isCatalog()) {
                $row = [
                    sprintf(
                        '%s: %s',
                        $product->productType?->name ?? 'Catalog',
                        $product->name ?? '—',
                    ),
                    $code,
                    (string) $amount,
                ];
            } else {
                $row = [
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

            if ($includeComments) {
                $row[] = $note;
            }

            $rows[] = $row;
        }

        if ($rows === []) {
            return '';
        }

        $body = self::formatItemsTable($rows, $includeComments);
        $collectionNotes = self::formatCollectionWarehouseNotes($products, $amounts);

        if ($collectionNotes === '') {
            return $body;
        }

        return $body."\n\n".$collectionNotes;
    }

    /**
     * Unique collection warehouse notes for products included in the amounts list.
     *
     * @param  Collection<int, Product>  $products
     * @param  array<string|int, int>  $amounts
     */
    public static function formatCollectionWarehouseNotes($products, array $amounts): string
    {
        $notesByCollection = [];

        foreach ($amounts as $productId => $amount) {
            if ((int) $amount <= 0) {
                continue;
            }

            $product = $products->get((int) $productId);
            if ($product === null) {
                continue;
            }

            $collection = $product->color?->collection;
            if ($collection === null) {
                continue;
            }

            $note = trim((string) ($collection->warehouse_note ?? ''));
            if ($note === '') {
                continue;
            }

            $name = trim((string) ($collection->name ?? ''));
            $key = (string) $collection->getKey();
            $notesByCollection[$key] = [
                'name' => $name !== '' ? $name : 'Collection',
                'note' => $note,
            ];
        }

        if ($notesByCollection === []) {
            return '';
        }

        $lines = ['Collection notes:'];
        foreach ($notesByCollection as $entry) {
            $lines[] = '- '.$entry['name'].': '.$entry['note'];
        }

        return implode("\n", $lines);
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
     * Plain-text pipe table (also parsed to HTML on send).
     *
     * @param  list<list<string>>  $rows
     */
    private static function formatItemsTable(array $rows, bool $includeComments = false): string
    {
        $header = $includeComments
            ? ['Item', 'Code', 'Qty', 'Comment']
            : ['Item', 'Code', 'Qty'];
        $colCount = count($header);
        $widths = [];
        for ($c = 0; $c < $colCount; $c++) {
            $widths[$c] = max(
                mb_strlen($header[$c]),
                ...array_map(fn (array $row): int => mb_strlen((string) ($row[$c] ?? '')), $rows),
            );
        }

        $pad = static function (string $value, int $width): string {
            $padLen = max(0, $width - mb_strlen($value));

            return $value.str_repeat(' ', $padLen);
        };

        $line = static function (array $cols) use ($pad, $widths, $colCount): string {
            $parts = [];
            for ($c = 0; $c < $colCount; $c++) {
                $parts[] = $pad((string) ($cols[$c] ?? ''), $widths[$c]);
            }

            return '| '.implode(' | ', $parts).' |';
        };

        $separator = '| '.implode(' | ', array_map(
            static fn (int $width): string => str_repeat('-', $width),
            $widths,
        )).' |';

        return implode("\n", [
            $line($header),
            $separator,
            ...array_map($line, $rows),
        ]);
    }

    /**
     * Convert pipe/--- tables in plain email bodies into HTML tables (email-client safe columns).
     */
    public static function enrichPlainBodyWithHtmlTables(string $text): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];
        $out = [];
        $i = 0;
        $count = count($lines);

        while ($i < $count) {
            if (
                self::isPipeRow($lines[$i])
                && ($i + 1) < $count
                && self::isPipeSeparator($lines[$i + 1])
            ) {
                $tableLines = [$lines[$i], $lines[$i + 1]];
                $i += 2;
                while ($i < $count && self::isPipeRow($lines[$i])) {
                    $tableLines[] = $lines[$i];
                    $i++;
                }

                $out[] = self::pipeLinesToHtmlTable($tableLines);

                continue;
            }

            $out[] = e($lines[$i]);
            $i++;
        }

        $html = implode("\n", $out);
        // Preserve paragraph breaks for non-table lines.
        $html = preg_replace("/\n{2,}/", "<br>\n<br>\n", $html) ?? $html;
        $html = preg_replace("/(?<!>)\n(?!<)/", "<br>\n", $html) ?? $html;

        return $html;
    }

    private static function isPipeRow(string $line): bool
    {
        $trim = trim($line);

        return $trim !== ''
            && str_contains($trim, '|')
            && ! self::isPipeSeparator($trim);
    }

    private static function isPipeSeparator(string $line): bool
    {
        $trim = trim($line);
        if ($trim === '' || ! str_contains($trim, '|')) {
            return false;
        }

        // e.g. | --- | --- | --- |  or  ---|---|---
        return (bool) preg_match('/^[\s|:-]+$/', $trim);
    }

    /**
     * @param  list<string>  $tableLines
     */
    private static function pipeLinesToHtmlTable(array $tableLines): string
    {
        $rows = [];
        foreach ($tableLines as $index => $line) {
            if ($index === 1 && self::isPipeSeparator($line)) {
                continue;
            }

            $cells = array_values(array_filter(
                array_map(static fn (string $cell): string => trim($cell), explode('|', $line)),
                static fn (string $cell): bool => $cell !== '',
            ));

            if ($cells === []) {
                continue;
            }

            $rows[] = $cells;
        }

        if ($rows === []) {
            return '';
        }

        $header = array_shift($rows);
        $thead = '<tr>'.implode('', array_map(
            static fn (string $cell): string => '<th style="border:1px solid #cbd5e1;padding:6px 8px;text-align:left;background:#f8fafc;font-family:Arial,Helvetica,sans-serif;font-size:12px;">'.e($cell).'</th>',
            $header,
        )).'</tr>';

        $tbody = '';
        foreach ($rows as $row) {
            // Pad/truncate to header width.
            $row = array_slice(array_pad($row, count($header), ''), 0, count($header));
            $tbody .= '<tr>'.implode('', array_map(
                static function (string $cell, int $idx) use ($header): string {
                    $label = strtolower(trim((string) ($header[$idx] ?? '')));
                    $align = $label === 'qty' ? 'right' : 'left';
                    $mono = $idx === 1 ? 'font-family:Consolas,Monaco,monospace;' : 'font-family:Arial,Helvetica,sans-serif;';

                    return '<td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:'.$align.';'.$mono.'font-size:13px;">'.e($cell).'</td>';
                },
                $row,
                array_keys($row),
            )).'</tr>';
        }

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;width:100%;max-width:100%;margin:12px 0;">'
            .'<thead>'.$thead.'</thead>'
            .'<tbody>'.$tbody.'</tbody>'
            .'</table>';
    }
}
