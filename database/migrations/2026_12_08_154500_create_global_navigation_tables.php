<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Move customize-menu from per-user tables to a single global menu layout.
 * Dashboard layout stays per-user on users.dashboard_layout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('navigation_groups', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('color', 32)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();

            $table->index('sort');
        });

        Schema::create('navigation_items', function (Blueprint $table): void {
            $table->id();
            $table->string('item_key');
            $table->boolean('visible')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->string('custom_label')->nullable();
            $table->foreignId('group_id')
                ->nullable()
                ->constrained('navigation_groups')
                ->nullOnDelete();
            $table->boolean('is_landing')->default(false);
            $table->timestamps();

            $table->unique('item_key');
            $table->index('sort');
            $table->index('is_landing');
        });

        if (! Schema::hasTable('user_navigation_items')) {
            return;
        }

        $sourceUserId = DB::table('user_navigation_items')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->value('user_id');

        if ($sourceUserId === null) {
            return;
        }

        $adminId = User::query()
            ->role(User::ROLE_ADMIN)
            ->whereIn('id', DB::table('user_navigation_items')->distinct()->pluck('user_id'))
            ->orderBy('id')
            ->value('id');

        if ($adminId !== null) {
            $sourceUserId = $adminId;
        }

        $oldGroups = DB::table('user_navigation_groups')
            ->where('user_id', $sourceUserId)
            ->orderBy('sort')
            ->get();

        $groupMap = [];
        $now = now();

        foreach ($oldGroups as $group) {
            $newId = DB::table('navigation_groups')->insertGetId([
                'name' => $group->name,
                'color' => $group->color,
                'sort' => $group->sort,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $groupMap[(int) $group->id] = $newId;
        }

        $oldItems = DB::table('user_navigation_items')
            ->where('user_id', $sourceUserId)
            ->orderBy('sort')
            ->get();

        $landingAssigned = false;

        foreach ($oldItems as $item) {
            $isLanding = ! $landingAssigned && (bool) $item->is_landing;
            if ($isLanding) {
                $landingAssigned = true;
            }

            $oldGroupId = $item->group_id !== null ? (int) $item->group_id : null;

            DB::table('navigation_items')->insert([
                'item_key' => $item->item_key,
                'visible' => (bool) $item->visible,
                'sort' => $item->sort,
                'custom_label' => $item->custom_label,
                'group_id' => $oldGroupId !== null ? ($groupMap[$oldGroupId] ?? null) : null,
                'is_landing' => $isLanding,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('navigation_items');
        Schema::dropIfExists('navigation_groups');
    }
};