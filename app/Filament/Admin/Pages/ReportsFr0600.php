<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Pages\Concerns\ShowsGeneratedReportFiles;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Support\ReportListLinks;
use App\Models\Invoice;
use App\Services\BankStatements\BankStatementDocumentMatcher;
use App\Services\Fr0600ReportBuilder;
use App\Services\Fr0600ReportDocumentGenerator;
use App\Services\PvmReportBuilder;
use App\Services\WorkTimeTimesheetPdfGenerator;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Throwable;
use UnitEnum;

class ReportsFr0600 extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;
    use ShowsGeneratedReportFiles;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static ?string $navigationLabel = 'FR0600 report';

    protected static ?string $title = 'FR0600 report';

    protected static ?string $slug = 'fr0600-report';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static ?int $navigationSort = 22;

    protected string $view = 'filament.admin.pages.reports-fr0600';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public function mount(): void
    {
        $this->form->fill([
            'month' => $this->defaultMonthKey(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('month')
                    ->label('Month')
                    ->options(fn (): array => WorkTimeTimesheetPdfGenerator::monthSelectOptions())
                    ->required()
                    ->native(false)
                    ->live(),
            ])
            ->columns(3);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->invoicesQuery())
            ->columns([
                Tables\Columns\TextColumn::make('invoice_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),

                ReportListLinks::linkInvoiceNumberColumn(
                    Tables\Columns\TextColumn::make('invoice_number')
                        ->label('Invoice no')
                        ->searchable()
                        ->placeholder('—')
                ),

                ReportListLinks::linkCompanyColumn(
                    Tables\Columns\TextColumn::make('contact.company_name')
                        ->label('Company')
                        ->searchable()
                        ->placeholder('—')
                ),

                Tables\Columns\TextColumn::make('direction')
                    ->label('Type')
                    ->getStateUsing(fn (Invoice $record): string => PvmReportBuilder::directionLabel(
                        PvmReportBuilder::direction($record),
                    )),

                Tables\Columns\TextColumn::make('vatRate.classificator')
                    ->label('PVM')
                    ->getStateUsing(fn (Invoice $record): string => PvmReportBuilder::rateLabel($record->vatRate))
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('sum_without_vat')
                    ->label('Net')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextColumn::make('vat')
                    ->label('VAT')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->sortable(),

                Tables\Columns\TextInputColumn::make('deductible_vat')
                    ->label('Deductible VAT')
                    ->type('number')
                    ->step(0.01)
                    ->alignEnd()
                    ->rules(['nullable', 'numeric', 'min:0'])
                    ->getStateUsing(fn (Invoice $record): string => number_format($record->deductibleVatAmount(), 2, '.', ''))
                    ->updateStateUsing(function (Invoice $record, mixed $state): void {
                        if ($state === null || $state === '') {
                            $record->forceFill([
                                'deductible_vat' => round((float) ($record->vat ?? 0), 2),
                            ])->save();

                            return;
                        }

                        $raw = is_string($state)
                            ? str_replace([' ', ','], ['', '.'], trim($state))
                            : $state;

                        $amount = is_numeric($raw) ? round((float) $raw, 2) : null;
                        if ($amount === null || $amount < 0) {
                            return;
                        }

                        $record->forceFill([
                            'deductible_vat' => $amount,
                        ])->save();
                    }),
            ])
            ->defaultSort('invoice_date')
            ->paginated([25, 50, 100]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->generateReportAction(),
        ];
    }

    public function generateReportAction(): Action
    {
        return Action::make('generateReport')
            ->label('Generate PDF')
            ->icon('heroicon-o-document-arrow-down')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading('Generate FR0600 declaration')
            ->modalDescription(function (): string {
                $report = $this->report();

                return sprintf(
                    'Save a branded FR0600 PDF for %s (field 36: %s) to Documents and SharePoint?',
                    $report['period_label'],
                    $report['labels']['36'],
                );
            })
            ->modalSubmitActionLabel('Generate')
            ->action(function (): void {
                $this->generateReport();
            });
    }

    public function generateReport(): void
    {
        [$year, $month] = $this->selectedPeriod();

        try {
            $document = Fr0600ReportDocumentGenerator::create($year, $month, auth()->user());
            $linked = BankStatementDocumentMatcher::autoLinkDeclarationsForPeriod($year, $month);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not generate report')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $body = 'The PDF was stored in Documents and uploaded to SharePoint.';
        if ($linked > 0) {
            $body .= ' Linked '.$linked.' matching bank payment(s).';
        }

        Notification::make()
            ->title('Report saved')
            ->body($body)
            ->success()
            ->actions([
                Action::make('openDocument')
                    ->label('Open document')
                    ->url(DocumentResource::getUrl('edit', ['record' => $document]))
                    ->openUrlInNewTab(),
            ])
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        [$year, $month] = $this->selectedPeriod();

        return Fr0600ReportBuilder::build($year, $month);
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function selectedPeriod(): array
    {
        $key = (string) ($this->data['month'] ?? $this->defaultMonthKey());
        $parts = explode('-', $key);

        $year = (int) ($parts[0] ?? now()->year);
        $month = (int) ($parts[1] ?? now()->month);

        if ($year < 2000 || $month < 1 || $month > 12) {
            $fallback = Carbon::parse($this->defaultMonthKey());

            return [(int) $fallback->year, (int) $fallback->month];
        }

        return [$year, $month];
    }

    private function defaultMonthKey(): string
    {
        $key = now()->copy()->subMonthNoOverflow()->format('Y-m');
        $options = WorkTimeTimesheetPdfGenerator::monthSelectOptions();

        if (array_key_exists($key, $options)) {
            return $key;
        }

        return now()->format('Y-m');
    }

    private function invoicesQuery(): Builder
    {
        [$year, $month] = $this->selectedPeriod();
        $period = Fr0600ReportBuilder::period($year, $month);

        return Invoice::query()
            ->with(['contact', 'vatRate'])
            ->whereDate('invoice_date', '>=', $period['from']->toDateString())
            ->whereDate('invoice_date', '<=', $period['until']->toDateString());
    }

    protected function generatedReportDocumentTypeName(): string
    {
        return Fr0600ReportDocumentGenerator::DOCUMENT_TYPE_NAME;
    }

    protected function generatedReportPeriodDate(): ?Carbon
    {
        [$year, $month] = $this->selectedPeriod();

        return Carbon::create($year, $month, 1)->endOfMonth();
    }
}
