<?php

namespace App\Filament\Admin\Pages;

use App\Services\OpenInvoicesReportBuilder;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class ReportsInvoicesChart extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Invoices chart';

    protected static ?string $title = 'Invoices chart';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.admin.pages.reports-invoices-chart';

    public function mount(): void
    {
        $this->redirect(OpenInvoices::getUrl([
            'side' => OpenInvoicesReportBuilder::SIDE_CHART,
        ]), navigate: true);
    }

    public static function canAccess(): bool
    {
        return OpenInvoices::canAccess();
    }
}
