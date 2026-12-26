<?php

namespace App\Filament\Admin\Pages;

use App\Services\OpenInvoicesReportBuilder;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class ReportsLatePayments extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-circle';

    protected static ?string $navigationLabel = 'Late payments';

    protected static ?string $title = 'Late payments';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.admin.pages.reports-late-payments';

    public function mount(): void
    {
        $this->redirect(OpenInvoices::getUrl([
            'bucket' => OpenInvoicesReportBuilder::BUCKET_LATE,
        ]), navigate: true);
    }

    public static function canAccess(): bool
    {
        return OpenInvoices::canAccess();
    }
}
