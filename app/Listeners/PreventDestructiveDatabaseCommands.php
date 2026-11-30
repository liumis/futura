<?php

namespace App\Listeners;

use App\Support\DestructiveDatabaseGuard;
use Illuminate\Console\Events\CommandStarting;

class PreventDestructiveDatabaseCommands
{
    public function handle(CommandStarting $event): void
    {
        DestructiveDatabaseGuard::handle($event);
    }
}
