<?php

namespace Tests\Unit;

use App\Support\DestructiveDatabaseGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class DestructiveDatabaseGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_allows_destructive_commands_against_testing_memory_database(): void
    {
        $this->assertTrue(DestructiveDatabaseGuard::isEphemeralDatabase());

        DestructiveDatabaseGuard::handle(new CommandStarting(
            'migrate:fresh',
            new ArrayInput([]),
            new NullOutput,
        ));

        $this->assertTrue(true);
    }

    public function test_blocks_destructive_commands_against_file_sqlite_without_allow_flag(): void
    {
        $path = database_path('guard-test-'.uniqid('', true).'.sqlite');
        touch($path);

        try {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => $path,
            ]);
            // Simulate local app (not PHPUnit testing env) for the guard check.
            $this->app['env'] = 'local';

            $this->assertFalse(DestructiveDatabaseGuard::isEphemeralDatabase());
            $this->assertFalse(DestructiveDatabaseGuard::isExplicitlyAllowed());

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Refusing `db:wipe`');

            DestructiveDatabaseGuard::handle(new CommandStarting(
                'db:wipe',
                new ArrayInput([]),
                new NullOutput,
            ));
        } finally {
            $this->app['env'] = 'testing';
            @unlink($path);
        }
    }

    public function test_allowed_wipe_creates_sqlite_backup_copy(): void
    {
        $path = database_path('guard-backup-src-'.uniqid('', true).'.sqlite');
        file_put_contents($path, 'sqlite-backup-probe');

        try {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => $path,
            ]);
            $this->app['env'] = 'local';

            $backup = DestructiveDatabaseGuard::backupSqliteIfPresent();

            $this->assertNotNull($backup);
            $this->assertFileExists($backup);
            $this->assertSame('sqlite-backup-probe', file_get_contents((string) $backup));
            @unlink((string) $backup);
        } finally {
            $this->app['env'] = 'testing';
            @unlink($path);
        }
    }
}
