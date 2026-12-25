<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reservations')) {
            Schema::create('reservations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
                $table->string('status')->default('reserved');
                $table->decimal('amount', 12, 2)->default(0);
                $table->text('warehouse_comment')->nullable();
                $table->timestamp('ready_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('converted_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();

                $table->index('status');
                $table->index(['user_id', 'status']);
            });
        }

        if (! Schema::hasTable('reservation_items')) {
            Schema::create('reservation_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->unsignedInteger('amount')->default(0);
                $table->timestamps();

                $table->unique(['reservation_id', 'product_id']);
            });
        }

        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'reservation_id')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->foreignId('reservation_id')->nullable()->after('user_id')->constrained('reservations')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'reservation_id')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('reservation_id');
            });
        }

        Schema::dropIfExists('reservation_items');
        Schema::dropIfExists('reservations');
    }
};
