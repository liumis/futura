<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SAM_KEY = 'page:App\\Filament\\Admin\\Pages\\ReportsSam';

    public function up(): void
    {
        if (! Schema::hasTable('navigation_items') || ! Schema::hasTable('navigation_groups')) {
            return;
        }

        if (DB::table('navigation_items')->where('item_key', self::SAM_KEY)->exists()) {
            DB::table('navigation_items')
                ->where('item_key', self::SAM_KEY)
                ->update([
                    'visible' => true,
                    'updated_at' => now(),
                ]);

            return;
        }

        if (! DB::table('navigation_items')->exists()) {
            return;
        }

        $financesGroupId = DB::table('navigation_groups')
            ->where('name', 'Finances')
            ->value('id');

        $gpm313Sort = DB::table('navigation_items')
            ->where('item_key', 'page:App\\Filament\\Admin\\Pages\\ReportsGpm313')
            ->value('sort');

        $sort = is_numeric($gpm313Sort)
            ? ((int) $gpm313Sort) + 1
            : ((int) DB::table('navigation_items')->max('sort')) + 1;

        DB::table('navigation_items')->insert([
            'item_key' => self::SAM_KEY,
            'visible' => true,
            'sort' => $sort,
            'custom_label' => null,
            'group_id' => $financesGroupId,
            'is_landing' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('navigation_items')) {
            return;
        }

        DB::table('navigation_items')->where('item_key', self::SAM_KEY)->delete();
    }
};
