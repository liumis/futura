<?php

namespace App\Console\Commands;

use App\Services\DocumentExpirationNotifier;
use Carbon\Carbon;
use Illuminate\Console\Command;

class NotifyDocumentExpirations extends Command
{
    protected $signature = 'app:notify-document-expirations {--date= : Base date (Y-m-d). Defaults to today.}';

    protected $description = 'Notify document approvers (and watchers) about expiration: 1 month, 2 weeks, and expired.';

    public function handle(): int
    {
        $base = filled((string) ($this->option('date') ?? ''))
            ? Carbon::parse((string) $this->option('date'))->startOfDay()
            : now()->startOfDay();

        $sent = DocumentExpirationNotifier::run($base);

        $this->info("Document expiration notifications processed: {$sent} user(s).");

        return self::SUCCESS;
    }
}
