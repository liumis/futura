<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('collections') || ! Schema::hasColumn('collections', 'sharepoint_files')) {
            return;
        }

        $path = database_path('data/collection-product-documents.json');
        if (! is_file($path)) {
            return;
        }

        $documents = json_decode((string) file_get_contents($path), true);
        if (! is_array($documents)) {
            return;
        }

        foreach ($documents as $name => $files) {
            if (! is_string($name) || ! is_array($files)) {
                continue;
            }

            DB::table('collections')
                ->where('name', $name)
                ->update([
                    'sharepoint_files' => json_encode($files),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('collections') || ! Schema::hasColumn('collections', 'sharepoint_files')) {
            return;
        }

        DB::table('collections')
            ->whereIn('name', ['Agnona', 'Argano', 'Borga', 'Paloma', 'Saramo'])
            ->update([
                'sharepoint_files' => null,
                'updated_at' => now(),
            ]);
    }
};
