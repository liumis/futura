<?php

namespace App\Console\Commands;

use App\Support\DestructiveDatabaseGuard;
use Illuminate\Console\Command;

class BackupLocalSqlite extends Command
{
    protected $signature = 'app:backup-sqlite';

    protected $description = 'Copy the current SQLite database file into database/backups/';

    public function handle(): int
    {
        $path = DestructiveDatabaseGuard::backupSqliteIfPresent();

        if ($path === null) {
            $this->warn('No on-disk SQLite database to back up (driver is not sqlite, or DB is :memory:).');

            return self::SUCCESS;
        }

        $this->info('SQLite backup written: '.$path);

        return self::SUCCESS;
    }
}
