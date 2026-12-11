<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'customer_order_number')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('customer_order_number')->nullable()->after('tracking_number');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'customer_order_number')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('customer_order_number');
        });
    }
};
