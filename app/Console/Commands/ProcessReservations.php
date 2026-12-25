<?php

namespace App\Console\Commands;

use App\Services\ReservationService;
use Illuminate\Console\Command;

class ProcessReservations extends Command
{
    protected $signature = 'app:process-reservations';

    protected $description = 'Mark reserved upcoming items ready when stock arrives, and cancel expired ready reservations.';

    public function handle(ReservationService $reservations): int
    {
        $ready = $reservations->fulfillReady();
        $cancelled = $reservations->cancelExpired();

        $this->info("Reservations ready: {$ready}. Cancelled: {$cancelled}.");

        return self::SUCCESS;
    }
}
