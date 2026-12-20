<?php

namespace App\Console\Commands;

use App\Services\RegularPaymentNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Console\Command;

class NotifyRegularPayments extends Command
{
    protected $signature = 'app:notify-regular-payments {--date= : Base date (Y-m-d). Defaults to today.}';

    protected $description = 'Notify finance users about upcoming regular payments and variable amounts to enter.';

    public function handle(): int
    {
        $base = filled((string) ($this->option('date') ?? ''))
            ? Carbon::parse((string) $this->option('date'))->startOfDay()
            : null;

        $sent = RegularPaymentNotifier::run($base);

        $this->info('Regular payment notifications processed: '.$sent);

        return self::SUCCESS;
    }
}
