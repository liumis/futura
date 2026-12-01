<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\OriginCountries\OriginCountryResource;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class CountriesRedirect extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationLabel = 'Countries';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    protected static ?string $slug = 'countries';

    protected string $view = 'filament.admin.pages.countries-redirect';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(): void
    {
        $this->redirect(OriginCountryResource::getUrl(), navigate: true);
    }

    public static function canAccess(): bool
    {
        return OriginCountryResource::canViewAny();
    }
}
