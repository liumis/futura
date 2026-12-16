<?php

use App\Filament\Admin\Pages\ReportsDu;
use App\Filament\Admin\Pages\ReportsGpm312;
use App\Filament\Admin\Pages\ReportsGpm313;
use App\Filament\Admin\Pages\ReportsSam;
use App\Models\NavigationGroup;
use App\Models\NavigationItem;
use App\Services\AdminNavigation;
use Illuminate\Database\Migrations\Migration;

/**
 * Customized menus may still pin GPM/SAM under Finances from before the move.
 * Re-home payroll report prefs into Employees & contracts so they nest under Reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! NavigationItem::query()->exists()) {
            return;
        }

        $employeesGroup = NavigationGroup::query()->firstOrCreate(
            ['name' => 'Employees & contracts'],
            ['color' => null, 'sort' => 50],
        );

        $keys = [
            AdminNavigation::keyForClass(ReportsDu::class),
            AdminNavigation::keyForClass(ReportsGpm313::class),
            AdminNavigation::keyForClass(ReportsSam::class),
            AdminNavigation::keyForClass(ReportsGpm312::class),
        ];

        NavigationItem::query()
            ->whereIn('item_key', $keys)
            ->update([
                'group_id' => $employeesGroup->getKey(),
                'visible' => true,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Payroll reports stay under Employees & contracts.
    }
};
