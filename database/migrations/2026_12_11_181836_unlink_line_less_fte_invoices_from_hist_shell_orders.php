<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prod cleanup: FTE invoices with no leather lines were imported with empty HIST|…
 * order shells (e.g. FTE0202 → order #204). Detach those invoices and drop orphan
 * HIST shells that have no order_items and no remaining invoices.
 *
 * Idempotent. Skipped in testing (no need to recreate this locally).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        if (! Schema::hasTable('invoices')
            || ! Schema::hasTable('orders')
            || ! Schema::hasTable('order_items')) {
            return;
        }

        $shellOrderIds = DB::table('orders')
            ->where('orders.name', 'like', 'HIST|%')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('order_items')
                    ->whereColumn('order_items.order_id', 'orders.id');
            })
            ->pluck('orders.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($shellOrderIds === []) {
            return;
        }

        // Detach FTE sales invoices from empty HIST shells.
        DB::table('invoices')
            ->whereNull('deleted_at')
            ->where('invoice_number', 'like', 'FTE%')
            ->whereIn('order_id', $shellOrderIds)
            ->update([
                'order_id' => null,
                'updated_at' => now(),
            ]);

        // Drop HIST shells that still have no items and no invoices left.
        $orphanIds = DB::table('orders')
            ->whereIn('orders.id', $shellOrderIds)
            ->where('orders.name', 'like', 'HIST|%')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('order_items')
                    ->whereColumn('order_items.order_id', 'orders.id');
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('invoices')
                    ->whereColumn('invoices.order_id', 'orders.id')
                    ->whereNull('invoices.deleted_at');
            })
            ->pluck('orders.id')
            ->all();

        if ($orphanIds !== []) {
            DB::table('orders')->whereIn('id', $orphanIds)->delete();
        }
    }

    public function down(): void
    {
        // One-way data cleanup; HIST shells are not reconstructed.
    }
};
