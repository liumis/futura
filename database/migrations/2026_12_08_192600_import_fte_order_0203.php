<?php

use App\Models\Order;
use App\Services\FuturaSalesInvoicePdfImporter;
use App\Services\HistoricalSalesOrderImporter;
use App\Services\OrderStockAllocator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Import FTE0203 (2026-12-08, Vinilas) as HIST|VINILAS|2026-12-08|FTE0203 order + invoice,
 * then deduct stock for the sold rolls (previous FTE HIST imports left stock untouched).
 * Snapshot lines use explicit rolls=1 (some AG*30 SKUs still have name=25, so meters→rolls is unsafe).
 * Snapshot: database/data/fte-orders-0203.json.
 * Idempotent by invoice number / FTE-suffixed order name / stock_reserved.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('orders')) {
            return;
        }

        $path = database_path('data/fte-orders-0203.json');
        if (! is_file($path)) {
            return;
        }

        /** @var array{rows?: list<array<string, mixed>>} $payload */
        $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $rows = $payload['rows'] ?? [];
        if ($rows === []) {
            return;
        }

        app(FuturaSalesInvoicePdfImporter::class)->importSnapshotRows($rows, linkBank: false);

        foreach ($rows as $row) {
            $invoiceNumber = strtoupper(trim((string) ($row['invoice_number'] ?? '')));
            $invoiceDate = trim((string) ($row['invoice_date'] ?? ''));
            $customerCode = strtoupper(trim((string) ($row['customer_code'] ?? '')));
            if ($invoiceNumber === '' || $invoiceDate === '' || $customerCode === '') {
                continue;
            }

            $historyName = HistoricalSalesOrderImporter::HISTORY_NAME_PREFIX
                .$customerCode.'|'
                .$invoiceDate.'|'
                .$invoiceNumber;

            $order = Order::query()
                ->with('orderItems')
                ->where('name', $historyName)
                ->first();

            if ($order === null || $order->stock_reserved) {
                continue;
            }

            // Completed HIST order: allocate stock now so likučiai reflect this sale.
            OrderStockAllocator::applyCreated($order);
        }
    }

    public function down(): void
    {
        // Keep imported HIST order / invoice / stock movement; not safely reversible.
    }
};
