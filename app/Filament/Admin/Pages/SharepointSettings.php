<?php

namespace App\Filament\Admin\Pages;

use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class SharepointSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cloud';

    protected static ?string $navigationLabel = 'SharePoint';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'sharepoint-settings';

    protected string $view = 'filament.admin.pages.sharepoint-settings';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(): void
    {
        $this->redirect(Integrations::getUrl(['tab' => 'sharepoint']), navigate: true);
    }

    public static function canAccess(): bool
    {
        return Integrations::canAccess();
    }
}
