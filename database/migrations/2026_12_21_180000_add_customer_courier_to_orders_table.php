<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'customer_courier')) {
                $table->boolean('customer_courier')->default(false)->after('warehouse_comment');
            }

            if (! Schema::hasColumn('orders', 'attachment')) {
                $table->string('attachment')->nullable()->after('customer_courier');
            }

            if (! Schema::hasColumn('orders', 'attachment_name')) {
                $table->string('attachment_name')->nullable()->after('attachment');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            foreach (['attachment_name', 'attachment', 'customer_courier'] as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
