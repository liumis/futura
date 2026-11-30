<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_settings', function (Blueprint $table): void {
            $table->string('default_from_email')->nullable()->after('email_test_mode');
            $table->string('default_from_name')->nullable()->after('default_from_email');
            $table->json('email_toggles')->nullable()->after('default_from_name');
        });
    }

    public function down(): void
    {
        Schema::table('system_settings', function (Blueprint $table): void {
            $table->dropColumn(['default_from_email', 'default_from_name', 'email_toggles']);
        });
    }
};
