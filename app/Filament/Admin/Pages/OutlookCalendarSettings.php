<?php

namespace App\Filament\Admin\Pages;

use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class OutlookCalendarSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationLabel = 'Outlook Calendar';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 8;

    protected static ?string $slug = 'outlook-calendar';

    protected string $view = 'filament.admin.pages.outlook-calendar-settings';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(): void
    {
        $this->redirect(Integrations::getUrl(['tab' => 'outlook']), navigate: true);
    }

    public static function canAccess(): bool
    {
        return Integrations::canAccess();
    }
}
