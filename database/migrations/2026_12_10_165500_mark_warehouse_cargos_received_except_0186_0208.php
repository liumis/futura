<?php

use App\Enums\CargoStatus;
use App\Enums\WarehouseImportStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mark warehouse orders (cargos) as received without touching product stock.
 * Keep 9611000186 and 9611000208 as in-transit (shipped / plaukia).
 * Also flip pending warehouse_import rows to received without importToStock().
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $keepShippedTrackings = [
        '9611000186',
        '9611000208',
    ];

    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('cargos')) {
            return;
        }

        $excludeIds = DB::table('cargos')
            ->whereIn('tracking', $this->keepShippedTrackings)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $today = now()->toDateString();

        // Status-only: do not call CargoReceiver / WarehouseImport::syncFromCargo / importToStock.
        $cargoQuery = DB::table('cargos')
            ->where(function ($q): void {
                $q->whereNull('status')
                    ->orWhere('status', '!=', CargoStatus::Received->value);
            })
            ->whereNotIn('tracking', $this->keepShippedTrackings);

        $cargoQuery->update([
            'status' => CargoStatus::Received->value,
            'actual_date' => DB::raw("COALESCE(actual_date, '{$today}')"),
            'updated_at' => now(),
        ]);

        if (! Schema::hasTable('warehouse_imports')) {
            return;
        }

        $importQuery = DB::table('warehouse_imports')
            ->where('status', '!=', WarehouseImportStatus::Received->value);

        if ($excludeIds !== []) {
            $importQuery->where(function ($q) use ($excludeIds): void {
                $q->whereNull('cargo_id')
                    ->orWhereNotIn('cargo_id', $excludeIds);
            });
        }

        $importQuery->update([
            'status' => WarehouseImportStatus::Received->value,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Irreversible on purpose — stock was already correct; only statuses were aligned.
    }
};
