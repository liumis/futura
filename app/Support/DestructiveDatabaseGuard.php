<?php

namespace App\Support;

use Illuminate\Console\Events\CommandStarting;
use RuntimeException;

/**
 * Blocks wipe-style Artisan commands against real databases unless explicitly allowed.
 * PHPUnit :memory: / testing stays unrestricted so RefreshDatabase keeps working.
 */
final class DestructiveDatabaseGuard
{
    /** @var list<string> */
    public const COMMANDS = [
        'migrate:fresh',
        'migrate:refresh',
        'db:wipe',
    ];

    public static function handle(CommandStarting $event): void
    {
        if (! in_array($event->command, self::COMMANDS, true)) {
            return;
        }

        if (self::isEphemeralDatabase()) {
            return;
        }

        if (! self::isExplicitlyAllowed()) {
            throw new RuntimeException(self::blockedMessage($event->command));
        }

        self::backupSqliteIfPresent();
    }

    public static function isEphemeralDatabase(): bool
    {
        if (app()->environment('testing')) {
            return true;
        }

        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");
        $database = (string) config("database.connections.{$connection}.database");

        return $driver === 'sqlite' && ($database === ':memory:' || $database === '');
    }

    public static function isExplicitlyAllowed(): bool
    {
        return filter_var(config('app.allow_destructive_db', false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function backupSqliteIfPresent(): ?string
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");
        $database = (string) config("database.connections.{$connection}.database");

        if ($driver !== 'sqlite' || $database === '' || $database === ':memory:' || ! is_file($database)) {
            return null;
        }

        $dir = database_path('backups');
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('Could not create database/backups for sqlite safety copy.');
        }

        $target = $dir.DIRECTORY_SEPARATOR.'database-'.date('Ymd-His').'.sqlite';
        if (! copy($database, $target)) {
            throw new RuntimeException('Failed to backup sqlite before destructive command: '.$database);
        }

        return $target;
    }

    public static function blockedMessage(string $command): string
    {
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        return implode("\n", [
            "Refusing `{$command}` against non-ephemeral database [{$connection}] {$database}.",
            'This protects the local/prod data file from accidental wipe (migrate:fresh / db:wipe / migrate:refresh).',
            'To proceed intentionally set ALLOW_DESTRUCTIVE_DB=1 in .env, then re-run.',
            'When allowed, a timestamped copy is written to database/backups/ for on-disk sqlite.',
            'PHPUnit :memory: databases are never blocked.',
        ]);
    }
}
