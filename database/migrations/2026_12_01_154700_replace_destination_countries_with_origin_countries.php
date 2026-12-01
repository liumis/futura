<?php

use App\Support\SchemaForeignKeys;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('destinations')) {
            return;
        }

        if (! Schema::hasColumn('destinations', 'origin_country_id')) {
            Schema::table('destinations', function (Blueprint $table): void {
                $table->unsignedBigInteger('origin_country_id')->nullable()->after(
                    Schema::hasColumn('destinations', 'shipping_setting_id') ? 'shipping_setting_id' : 'id'
                );
            });
        }

        if (Schema::hasTable('countries') && Schema::hasColumn('destinations', 'country_id')) {
            foreach (DB::table('countries')->get(['id', 'name']) as $country) {
                $name = trim((string) $country->name);
                if ($name === '') {
                    continue;
                }

                $originCountryId = DB::table('origin_countries')->where('name', $name)->value('id');

                if ($originCountryId === null) {
                    $originCountryId = DB::table('origin_countries')->insertGetId([
                        'name' => $name,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('destinations')
                    ->where('country_id', $country->id)
                    ->whereNull('origin_country_id')
                    ->update(['origin_country_id' => $originCountryId]);
            }
        }

        $fallbackOriginCountryId = DB::table('origin_countries')->orderBy('name')->value('id');

        if ($fallbackOriginCountryId === null) {
            $fallbackOriginCountryId = DB::table('origin_countries')->insertGetId([
                'name' => 'Lithuania',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('destinations')
            ->whereNull('origin_country_id')
            ->update(['origin_country_id' => $fallbackOriginCountryId]);

        SchemaForeignKeys::dropColumnIfExists('destinations', 'country_id');

        if (! SchemaForeignKeys::hasOnColumn('destinations', 'origin_country_id')) {
            Schema::table('destinations', function (Blueprint $table): void {
                $table->foreign('origin_country_id')
                    ->references('id')
                    ->on('origin_countries')
                    ->restrictOnDelete();
            });
        }

        Schema::dropIfExists('countries');
    }

    public function down(): void
    {
        if (! Schema::hasTable('countries')) {
            Schema::create('countries', function (Blueprint $table): void {
                $table->id();
                $table->string('name')->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('destinations')) {
            return;
        }

        if (! Schema::hasColumn('destinations', 'country_id')) {
            Schema::table('destinations', function (Blueprint $table): void {
                $table->unsignedBigInteger('country_id')->nullable()->after(
                    Schema::hasColumn('destinations', 'shipping_setting_id') ? 'shipping_setting_id' : 'id'
                );
            });
        }

        if (Schema::hasColumn('destinations', 'origin_country_id')) {
            foreach (DB::table('origin_countries')->get(['id', 'name']) as $origin) {
                $countryId = DB::table('countries')->where('name', $origin->name)->value('id');

                if ($countryId === null) {
                    $countryId = DB::table('countries')->insertGetId([
                        'name' => $origin->name,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('destinations')
                    ->where('origin_country_id', $origin->id)
                    ->update(['country_id' => $countryId]);
            }
        }

        $fallbackCountryId = DB::table('countries')->orderBy('name')->value('id');

        if ($fallbackCountryId !== null) {
            DB::table('destinations')
                ->whereNull('country_id')
                ->update(['country_id' => $fallbackCountryId]);
        }

        SchemaForeignKeys::dropColumnIfExists('destinations', 'origin_country_id');

        if (! SchemaForeignKeys::hasOnColumn('destinations', 'country_id')) {
            Schema::table('destinations', function (Blueprint $table): void {
                $table->foreign('country_id')
                    ->references('id')
                    ->on('countries')
                    ->restrictOnDelete();
            });
        }
    }
};
