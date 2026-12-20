<?php

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\InAppNotificationPreferences;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('regular_payments')) {
            Schema::create('regular_payments', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('payee')->nullable();
                $table->string('periodicity', 16);
                $table->boolean('fixed_price')->default(true);
                $table->decimal('amount', 12, 2)->nullable();
                $table->date('starts_on');
                $table->date('ends_on');
                $table->unsignedTinyInteger('notify_days_before')->default(7);
                $table->text('notes')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('regular_payment_periods')) {
            Schema::create('regular_payment_periods', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('regular_payment_id')->constrained('regular_payments')->cascadeOnDelete();
                $table->string('period_key', 16);
                $table->date('due_on');
                $table->decimal('amount', 12, 2)->nullable();
                $table->string('note')->nullable();
                $table->timestamp('recorded_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamp('notified_at')->nullable();
                $table->timestamps();

                $table->unique(['regular_payment_id', 'period_key']);
                $table->index('due_on');
            });
        }

        $this->enableNotificationDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('regular_payment_periods');
        Schema::dropIfExists('regular_payments');
    }

    private function enableNotificationDefaults(): void
    {
        if (! Schema::hasTable('role_notification_defaults') || ! Schema::hasTable('roles')) {
            return;
        }

        $type = NotificationType::RegularPayment->value;
        $enabledFor = [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ACCOUNTANT,
        ];
        $now = now();

        foreach (Role::query()->where('guard_name', 'web')->get(['id', 'name']) as $role) {
            $enabled = in_array($role->name, $enabledFor, true);
            $existing = DB::table('role_notification_defaults')
                ->where('role_id', $role->id)
                ->where('notification_type', $type)
                ->first();

            if ($existing !== null) {
                DB::table('role_notification_defaults')
                    ->where('id', $existing->id)
                    ->update([
                        'enabled' => $enabled,
                        'updated_at' => $now,
                    ]);

                continue;
            }

            DB::table('role_notification_defaults')->insert([
                'role_id' => $role->id,
                'notification_type' => $type,
                'enabled' => $enabled,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        InAppNotificationPreferences::clearCache();
    }
};
