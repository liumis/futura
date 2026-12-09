<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'weight')) {
                $table->decimal('weight', 10, 4)->nullable()->after('cost');
            }
            if (! Schema::hasColumn('products', 'tube_weight')) {
                $table->decimal('tube_weight', 10, 4)->nullable()->after('weight');
            }
            if (! Schema::hasColumn('products', 'box_weight')) {
                $table->decimal('box_weight', 10, 4)->nullable()->after('tube_weight');
            }
            if (! Schema::hasColumn('products', 'bag_weight')) {
                $table->decimal('bag_weight', 10, 4)->nullable()->after('box_weight');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        Schema::table('products', function (Blueprint $table): void {
            foreach (['weight', 'tube_weight', 'box_weight', 'bag_weight'] as $column) {
                if (Schema::hasColumn('products', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
