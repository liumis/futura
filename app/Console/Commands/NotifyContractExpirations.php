<?php

namespace App\Console\Commands;

use App\Services\ContractExpirationNotifier;
use Carbon\Carbon;
use Illuminate\Console\Command;

class NotifyContractExpirations extends Command
{
    protected $signature = 'app:notify-contract-expirations {--date= : Base date (Y-m-d). Defaults to today.}';

    protected $description = 'Notify employee and responsible users about fixed-term contracts ending in 1 month (in-app + email).';

    public function handle(): int
    {
        $base = filled((string) ($this->option('date') ?? ''))
            ? Carbon::parse((string) $this->option('date'))->startOfDay()
            : null;

        $sent = ContractExpirationNotifier::run($base);

        $this->info("Fixed-term contract expiration notifications processed: {$sent} recipient(s).");

        return self::SUCCESS;
    }
}
