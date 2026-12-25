<?php

use App\Support\OrderComment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cargos') && ! Schema::hasColumn('cargos', 'comment')) {
            Schema::table('cargos', function (Blueprint $table): void {
                $table->text('comment')->nullable()->after('status');
            });
        }

        if (Schema::hasTable('orders')
            && Schema::hasColumn('orders', 'warehouse_comment')
            && Schema::hasTable('order_items')
            && Schema::hasColumn('order_items', 'notes')) {
            $orderIds = DB::table('order_items')
                ->whereNotNull('notes')
                ->where('notes', '!=', '')
                ->distinct()
                ->pluck('order_id');

            foreach ($orderIds as $orderId) {
                $notes = DB::table('order_items')
                    ->where('order_id', $orderId)
                    ->whereNotNull('notes')
                    ->pluck('notes');
                $existing = DB::table('orders')->where('id', $orderId)->value('warehouse_comment');
                $merged = OrderComment::merge(is_string($existing) ? $existing : null, $notes);

                DB::table('orders')->where('id', $orderId)->update([
                    'warehouse_comment' => $merged,
                ]);
            }
        }

        if (Schema::hasTable('cargos')
            && Schema::hasColumn('cargos', 'comment')
            && Schema::hasTable('cargo_items')
            && Schema::hasColumn('cargo_items', 'notes')) {
            $cargoIds = DB::table('cargo_items')
                ->whereNotNull('notes')
                ->where('notes', '!=', '')
                ->distinct()
                ->pluck('cargo_id');

            foreach ($cargoIds as $cargoId) {
                $notes = DB::table('cargo_items')
                    ->where('cargo_id', $cargoId)
                    ->whereNotNull('notes')
                    ->pluck('notes');
                $existing = DB::table('cargos')->where('id', $cargoId)->value('comment');
                $merged = OrderComment::merge(is_string($existing) ? $existing : null, $notes);

                DB::table('cargos')->where('id', $cargoId)->update([
                    'comment' => $merged,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cargos') && Schema::hasColumn('cargos', 'comment')) {
            Schema::table('cargos', function (Blueprint $table): void {
                $table->dropColumn('comment');
            });
        }
    }
};
