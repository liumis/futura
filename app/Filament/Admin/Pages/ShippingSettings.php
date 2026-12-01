<?php

namespace App\Filament\Admin\Pages;

use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class ShippingSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-8-tooth';

    protected static ?string $navigationLabel = 'Shipping settings';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 9;

    protected static ?string $slug = 'shipping-settings';

    protected string $view = 'filament.admin.pages.shipping-settings';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(): void
    {
        $this->redirect(StockSettings::getUrl(['tab' => 'shipping']), navigate: true);
    }

    public static function canAccess(): bool
    {
        return StockSettings::canAccess();
    }
}
