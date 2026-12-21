<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Concerns\HasReportMonthQuickFilter;
use App\Services\SalesMapReportBuilder;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use UnitEnum;

class ReportsSalesMap extends Page implements HasForms
{
    use HasReportMonthQuickFilter;
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map';

    protected static ?string $navigationLabel = 'Sales map';

    protected static ?string $title = 'Sales map';

    protected static string|UnitEnum|null $navigationGroup = 'Products and orders';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.admin.pages.reports-sales-map';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->data = [
            ...$this->defaultReportMonthRangeFill(),
            'metric' => SalesMapReportBuilder::METRIC_AVG_METERS,
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                ...$this->reportMonthRangeFilters(),

                Select::make('metric')
                    ->label('Show')
                    ->options([
                        SalesMapReportBuilder::METRIC_AVG_METERS => 'Average meters / month',
                        SalesMapReportBuilder::METRIC_PER_MILLION => 'Average / population (millions)',
                    ])
                    ->default(SalesMapReportBuilder::METRIC_AVG_METERS)
                    ->native(false)
                    ->live(),
            ])
            ->columns(4);
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return SalesMapReportBuilder::build(
            $this->data['from'] ?? null,
            $this->data['until'] ?? null,
            $this->data['metric'] ?? SalesMapReportBuilder::METRIC_AVG_METERS,
        );
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }
}
