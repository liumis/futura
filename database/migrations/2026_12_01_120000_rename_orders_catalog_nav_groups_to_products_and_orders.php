<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('user_navigation_groups')
            ->where('name', 'Orders')
            ->update(['name' => 'Products and orders']);

        $catalogGroups = DB::table('user_navigation_groups')
            ->where('name', 'Catalog')
            ->orderBy('id')
            ->get(['id', 'user_id', 'sort']);

        foreach ($catalogGroups as $catalog) {
            $targetId = DB::table('user_navigation_groups')
                ->where('user_id', $catalog->user_id)
                ->where('name', 'Products and orders')
                ->value('id');

            if ($targetId === null) {
                DB::table('user_navigation_groups')
                    ->where('id', $catalog->id)
                    ->update(['name' => 'Products and orders']);

                continue;
            }

            DB::table('user_navigation_items')
                ->where('group_id', $catalog->id)
                ->update(['group_id' => $targetId]);

            DB::table('user_navigation_groups')
                ->where('id', $catalog->id)
                ->delete();
        }
    }

    public function down(): void
    {
        DB::table('user_navigation_groups')
            ->where('name', 'Products and orders')
            ->update(['name' => 'Orders']);
    }
};
