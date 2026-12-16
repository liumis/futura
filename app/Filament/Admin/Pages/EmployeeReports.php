<?php

namespace App\Filament\Admin\Pages;

use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Parent navigation item for payroll / Sodra / GPM reports under Employees & contracts.
 */
class EmployeeReports extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static ?string $navigationLabel = 'Reports';

    protected static ?string $title = 'Payroll reports';

    protected static ?string $slug = 'employee-reports';

    protected static string|UnitEnum|null $navigationGroup = 'Employees & contracts';

    protected static ?int $navigationSort = 90;

    protected string $view = 'filament.admin.pages.employee-reports';

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    /**
     * @return list<array{label: string, description: string, url: string}>
     */
    public function reportLinks(): array
    {
        $links = [];

        if (ReportsDu::canAccess()) {
            $links[] = [
                'label' => ReportsDu::getNavigationLabel(),
                'description' => 'Darbo užmokesčio priskaitymo žiniaraštis — filter by month and employee, generate PDF.',
                'url' => ReportsDu::getUrl(),
            ];
        }

        if (ReportsGpm313::canAccess()) {
            $links[] = [
                'label' => ReportsGpm313::getNavigationLabel(),
                'description' => 'Monthly income-tax declaration (employment GPM + dividends).',
                'url' => ReportsGpm313::getUrl(),
            ];
        }

        if (ReportsSam::canAccess()) {
            $links[] = [
                'label' => ReportsSam::getNavigationLabel(),
                'description' => 'Sodra SAM declaration for the selected month.',
                'url' => ReportsSam::getUrl(),
            ];
        }

        if (ReportsGpm312::canAccess()) {
            $links[] = [
                'label' => ReportsGpm312::getNavigationLabel(),
                'description' => 'Annual GPM312 declaration lines.',
                'url' => ReportsGpm312::getUrl(),
            ];
        }

        return $links;
    }
}
