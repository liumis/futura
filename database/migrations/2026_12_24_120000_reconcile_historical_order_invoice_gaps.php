<?php

use App\Services\HistoricalOrderInvoiceReconciler;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Merge historical sales orders that were imported twice: once from warehouse
 * sales without an invoice, and once from the FTE invoice. Also attach invoices
 * that uniquely match a remaining uninvoiced historical order.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        if (! Schema::hasTable('orders')
            || ! Schema::hasTable('order_items')
            || ! Schema::hasTable('invoices')) {
            return;
        }

        app(HistoricalOrderInvoiceReconciler::class)->reconcile();
    }

    public function down(): void
    {
        // One-way data repair; merged historical orders are not split again.
    }
};
