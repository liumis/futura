<?php

namespace App\Console\Commands;

use App\Services\PendingOrderAutoConfirm;
use Illuminate\Console\Command;

class ConfirmPendingOrders extends Command
{
    protected $signature = 'app:confirm-pending-orders';

    protected $description = 'Confirm customer orders that stayed Pending longer than the 2-hour edit window.';

    public function handle(PendingOrderAutoConfirm $autoConfirm): int
    {
        $confirmed = $autoConfirm->confirmExpired();

        $this->info("Pending orders confirmed: {$confirmed}.");

        return self::SUCCESS;
    }
}
