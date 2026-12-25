<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

class DefaultCustomerPaymentTerm
{
    public function apply(): int
    {
        if (! Schema::hasColumn('users', 'payment_term') || ! Schema::hasTable('roles')) {
            return 0;
        }

        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        return User::withTrashed()
            ->role(User::ROLE_CUSTOMER)
            ->whereNull('payment_term')
            ->update(['payment_term' => Invoice::DEFAULT_PAYMENT_TERM_DAYS]);
    }
}
