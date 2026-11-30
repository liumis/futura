<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_settings', function (Blueprint $table): void {
            $table->string('fulfillment_from_email')->nullable()->after('fulfillment_warehouse_email');
            $table->string('fulfillment_cc_email')->nullable()->after('fulfillment_from_email');
        });
    }

    public function down(): void
    {
        Schema::table('shipping_settings', function (Blueprint $table): void {
            $table->dropColumn(['fulfillment_from_email', 'fulfillment_cc_email']);
        });
    }
};
