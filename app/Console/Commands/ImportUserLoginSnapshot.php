<?php

namespace App\Console\Commands;

use App\Services\UserLoginSnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Throwable;

class ImportUserLoginSnapshot extends Command
{
    protected $signature = 'app:import-user-login-snapshot {path : Path to the login snapshot JSON file}';

    protected $description = 'Import a user login snapshot into the local database';

    public function handle(): int
    {
        try {
            $snapshot = UserLoginSnapshot::readFile((string) $this->argument('path'));
            $result = UserLoginSnapshot::importLocal($snapshot);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Snapshot import failed.');

            return self::FAILURE;
        }

        $user = $result['user'];
        $hash = (string) $user->getAuthPassword();
        $info = password_get_info($hash);

        $this->info('Imported login snapshot for '.$user->email);
        $this->line('Local user id: '.$user->getKey());
        $this->line('Created local user: '.($result['created'] ? 'yes' : 'no'));
        $this->line('Roles: '.($user->getRoleNames()->implode(', ') ?: '—'));
        $this->line('Active: '.($user->isActive() ? 'yes' : 'no'));
        $this->line('Deleted: '.($user->trashed() ? 'yes' : 'no'));
        $this->line('Hash algorithm: '.$info['algoName']);
        $this->line('Hash length: '.strlen($hash));
        $this->line('Stored as hash: '.(Hash::isHashed($hash) ? 'yes' : 'no'));
        $this->line('Email length: '.strlen((string) $user->email));
        $this->line('Email hex: '.bin2hex((string) $user->email));
        $this->line('Password set: '.$user->displayDateTime($user->password_changed_at));
        $this->line('Last login: '.$user->displayDateTime($user->last_login_at));

        if (is_string($result['backup_path']) && $result['backup_path'] !== '') {
            $this->line('Previous local login fields backed up.');
        }

        return self::SUCCESS;
    }
}
