<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_shipping_addresses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('label')->nullable();
            $table->string('company_name')->nullable();
            $table->string('company_code')->nullable();
            $table->string('company_vat')->nullable();
            $table->text('address');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('source')->nullable(); // futura|karmman|legacy|manual
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['user_id', 'is_default']);
        });

        // Seed one default address from legacy company_shipping_address / company_address (customers only).
        $customerRoleId = DB::table('roles')
            ->where('name', \App\Models\User::ROLE_CUSTOMER)
            ->where('guard_name', 'web')
            ->value('id');

        $customers = DB::table('users')
            ->whereNull('deleted_at')
            ->when($customerRoleId, function ($query) use ($customerRoleId): void {
                $query->whereIn('id', function ($sub) use ($customerRoleId): void {
                    $sub->select('model_id')
                        ->from('model_has_roles')
                        ->where('role_id', $customerRoleId)
                        ->where('model_type', \App\Models\User::class);
                });
            })
            ->where(function ($query): void {
                $query
                    ->whereNotNull('company_shipping_address')
                    ->orWhereNotNull('company_address');
            })
            ->get(['id', 'company_name', 'company_code', 'company_vat', 'company_address', 'company_shipping_address', 'email', 'phone']);

        $now = now();
        foreach ($customers as $customer) {
            $address = trim((string) ($customer->company_shipping_address ?: $customer->company_address ?: ''));
            if ($address === '') {
                continue;
            }

            DB::table('customer_shipping_addresses')->insert([
                'user_id' => $customer->id,
                'label' => 'Default',
                'company_name' => $customer->company_name,
                'company_code' => $customer->company_code,
                'company_vat' => $customer->company_vat,
                'address' => $address,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'source' => 'legacy',
                'is_default' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_shipping_addresses');
    }
};
