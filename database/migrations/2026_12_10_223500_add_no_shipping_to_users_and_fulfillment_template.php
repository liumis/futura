<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'no_shipping')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('no_shipping')->default(false)->after('export');
            });
        }

        if (! Schema::hasColumn('shipping_settings', 'fulfillment_mail_template_no_shipping_id')) {
            Schema::table('shipping_settings', function (Blueprint $table): void {
                $table->unsignedBigInteger('fulfillment_mail_template_no_shipping_id')
                    ->nullable()
                    ->after('fulfillment_mail_template_id');

                $table->foreign('fulfillment_mail_template_no_shipping_id', 'ss_fulfillment_tpl_no_ship_fk')
                    ->references('id')
                    ->on('mail_templates')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('shipping_settings', 'fulfillment_mail_template_no_shipping_id')) {
            Schema::table('shipping_settings', function (Blueprint $table): void {
                $table->dropForeign('ss_fulfillment_tpl_no_ship_fk');
                $table->dropColumn('fulfillment_mail_template_no_shipping_id');
            });
        }

        if (Schema::hasColumn('users', 'no_shipping')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('no_shipping');
            });
        }
    }
};
