<?php

namespace App\Filament\Admin\Pages;

use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class DokobitSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?string $navigationLabel = 'Dokobit';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'dokobit-settings';

    protected string $view = 'filament.admin.pages.dokobit-settings';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(): void
    {
        $this->redirect(Integrations::getUrl(['tab' => 'dokobit']), navigate: true);
    }

    public static function canAccess(): bool
    {
        return Integrations::canAccess();
    }
}
