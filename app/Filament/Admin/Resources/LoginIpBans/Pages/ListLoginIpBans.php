<?php

namespace App\Filament\Admin\Resources\LoginIpBans\Pages;

use App\Filament\Admin\Resources\LoginIpBans\LoginIpBanResource;
use App\Filament\Admin\Resources\Pages\ListRecords;

class ListLoginIpBans extends ListRecords
{
    protected static string $resource = LoginIpBanResource::class;

    public function getSubheading(): ?string
    {
        return 'An IP is blocked after 5 failed sign-in attempts within 5 minutes. Administrators, managers, and accountants can unblock it.';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
