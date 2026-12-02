<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('directory_contact_comments') || ! Schema::hasTable('users')) {
            return;
        }

        $kristinaId = DB::table('users')
            ->where('email', 'kristina@futuratextiles.eu')
            ->value('id');

        if ($kristinaId === null) {
            $kristinaId = DB::table('users')
                ->where('name', 'like', 'Kristina%')
                ->where('surname', 'like', 'Arman%')
                ->value('id');
        }

        if ($kristinaId === null) {
            return;
        }

        DB::table('directory_contact_comments')
            ->whereNull('user_id')
            ->update(['user_id' => (int) $kristinaId]);
    }

    public function down(): void
    {
        // Irreversible data backfill.
    }
};
