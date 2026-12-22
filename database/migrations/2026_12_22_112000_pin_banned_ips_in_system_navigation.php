<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ITEM_KEY = 'resource:App\\Filament\\Admin\\Resources\\LoginIpBans\\LoginIpBanResource';

    public function up(): void
    {
        if (! Schema::hasTable('navigation_items') || ! Schema::hasTable('navigation_groups')) {
            return;
        }

        if (! DB::table('navigation_items')->exists()) {
            return;
        }

        $groupId = $this->systemGroupId();

        if (DB::table('navigation_items')->where('item_key', self::ITEM_KEY)->exists()) {
            DB::table('navigation_items')
                ->where('item_key', self::ITEM_KEY)
                ->update([
                    'visible' => true,
                    'group_id' => $groupId,
                    'custom_label' => 'Banned IPs',
                    'updated_at' => now(),
                ]);

            return;
        }

        $logsSort = DB::table('navigation_items')
            ->where('item_key', 'resource:App\\Filament\\Admin\\Resources\\ActivityLogs\\ActivityLogResource')
            ->value('sort');

        $sort = is_numeric($logsSort)
            ? ((int) $logsSort) + 1
            : ((int) DB::table('navigation_items')->max('sort')) + 1;

        DB::table('navigation_items')->insert([
            'item_key' => self::ITEM_KEY,
            'visible' => true,
            'sort' => $sort,
            'custom_label' => 'Banned IPs',
            'group_id' => $groupId,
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

        DB::table('navigation_items')->where('item_key', self::ITEM_KEY)->delete();
    }

    private function systemGroupId(): ?int
    {
        $named = DB::table('navigation_groups')->where('name', 'System')->value('id');
        if (is_numeric($named)) {
            return (int) $named;
        }

        $siblingGroupId = DB::table('navigation_items')
            ->whereIn('item_key', [
                'resource:App\\Filament\\Admin\\Resources\\ActivityLogs\\ActivityLogResource',
                'resource:App\\Filament\\Admin\\Resources\\Users\\UserResource',
            ])
            ->whereNotNull('group_id')
            ->value('group_id');

        return is_numeric($siblingGroupId) ? (int) $siblingGroupId : null;
    }
};
