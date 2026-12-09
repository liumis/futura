<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Pages\Concerns\ShowsGeneratedReportFiles;
use App\Filament\Admin\Resources\Contacts\ContactResource;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\VatRate;
use App\Services\Fr0564ReportBuilder;
use App\Services\Fr0564ReportDocumentGenerator;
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
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Throwable;
use UnitEnum;

class ReportsFr0564 extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;
    use ShowsGeneratedReportFiles;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationLabel = '0564 export';

    protected static ?string $title = '0564 export';

    protected static ?string $slug = 'fr0564-export';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static ?int $navigationSort = 26;

    protected string $view = 'filament.admin.pages.reports-fr0564';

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
            'contact_id' => null,
            'country' => null,
            'vat_classificator' => null,
            'group_by' => 'none',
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

                Select::make('contact_id')
                    ->label('Company')
                    ->options(fn (): array => $this->companyFilterOptions())
                    ->searchable()
                    ->preload()
                    ->placeholder('All companies')
                    ->native(false)
                    ->live(),

                Select::make('country')
                    ->label('Country')
                    ->options(fn (): array => $this->countryFilterOptions())
                    ->searchable()
                    ->placeholder('All countries')
                    ->native(false)
                    ->live(),

                Select::make('vat_classificator')
                    ->label('PVM code')
                    ->options(fn (): array => $this->pvmFilterOptions())
                    ->placeholder('All PVM codes')
                    ->native(false)
                    ->live(),

                Select::make('group_by')
                    ->label('Group by')
                    ->options([
                        'none' => 'No grouping',
                        'company' => 'Company',
                        'country' => 'Country',
                    ])
                    ->native(false)
                    ->live(),
            ])
            ->columns(5);
    }

    public function table(Table $table): Table
    {
        $groupBy = (string) ($this->data['group_by'] ?? 'none');

        $table = $table
            ->query(fn (): Builder => $this->invoicesQuery())
            ->columns([
                Tables\Columns\TextColumn::make('invoice_date')
                    ->label('Date')
                    ->date()
                    ->sortable(),

                Tables\Columns\TextColumn::make('invoice_number')
                    ->label('Invoice no')
                    ->searchable()
                    ->placeholder('—')
                    ->action($this->invoiceQuickViewTableAction())
                    ->color('primary'),

                Tables\Columns\TextColumn::make('contact.company_name')
                    ->label('Company')
                    ->searchable()
                    ->placeholder('—')
                    ->url(fn (Invoice $record): ?string => filled($record->contact_id)
                        ? ContactResource::getUrl('edit', ['record' => $record->contact_id])
                        : null)
                    ->color('primary'),

                Tables\Columns\TextColumn::make('country')
                    ->label('Country')
                    ->getStateUsing(function (Invoice $record): string {
                        return Fr0564ReportBuilder::partner($record)[0] ?? '—';
                    }),

                Tables\Columns\TextColumn::make('eu_vat')
                    ->label('EU VAT')
                    ->getStateUsing(function (Invoice $record): string {
                        return Fr0564ReportBuilder::partner($record)[1] ?: '—';
                    }),

                Tables\Columns\TextColumn::make('vatRate.classificator')
                    ->label('PVM')
                    ->getStateUsing(fn (Invoice $record): string => PvmReportBuilder::rateLabel($record->vatRate))
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('sum_without_vat')
                    ->label('Net')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->sortable(),
            ])
            ->defaultSort('invoice_date')
            ->groups([
                $this->companyGroup(),
                $this->countryGroup(),
            ])
            ->recordActions([
                $this->invoiceQuickViewTableAction(),
                Action::make('openInvoice')
                    ->label('Open in Invoices')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Invoice $record): string => Invoices::getUrl([
                        'edit_invoice' => $record->getKey(),
                    ])),
            ])
            ->groupingSettingsHidden()
            ->paginated([25, 50, 100]);

        if ($groupBy === 'company') {
            $table->defaultGroup('contact_id');
        } elseif ($groupBy === 'country') {
            $table->defaultGroup('country');
        }

        return $table;
    }

    private function invoiceQuickViewTableAction(): Action
    {
        return Action::make('quick_view')
            ->label('Quick view')
            ->icon('heroicon-o-eye')
            ->modalHeading(fn (Invoice $record): string => 'Invoice'.(
                filled($record->invoice_number)
                    ? ' '.$record->invoice_number
                    : ' #'.$record->getKey()
            ))
            ->modalContent(function (Invoice $record): Htmlable {
                $record->loadMissing([
                    'contact',
                    'vatRate',
                    'incomeType',
                    'expenseType',
                    'order.user',
                    'order.orderItems.product.color.collection',
                    'order.package',
                ]);

                return new HtmlString(
                    view('filament.admin.components.invoice-quick-view', [
                        'invoice' => $record,
                    ])->render()
                );
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth('5xl');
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
            ->modalHeading('Generate FR0564 declaration')
            ->modalDescription(function (): string {
                $report = $this->report();

                return sprintf(
                    'Save a branded FR0564 PDF for %s (field 16: %s) to Documents and SharePoint?',
                    $report['period_label'],
                    $report['field16_label'],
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
            $document = Fr0564ReportDocumentGenerator::create($year, $month, auth()->user());
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Could not generate report')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Report saved')
            ->body('The PDF was stored in Documents and uploaded to SharePoint.')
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

        return Fr0564ReportBuilder::build($year, $month);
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

    private function companyGroup(): Group
    {
        return Group::make('contact_id')
            ->label('Company')
            ->titlePrefixedWithLabel(false)
            ->collapsible()
            ->getTitleFromRecordUsing(function (Invoice $record): string {
                $contact = $record->contact;
                $name = $contact instanceof Contact
                    ? trim((string) $contact->company_name)
                    : '';

                return $name !== '' ? $name : '—';
            })
            ->orderQueryUsing(function (Builder $query, string $direction): Builder {
                return $query
                    ->orderBy('contact_id', $direction)
                    ->orderBy('invoice_date')
                    ->orderBy('id');
            });
    }

    private function countryGroup(): Group
    {
        return Group::make('country')
            ->label('Country')
            ->titlePrefixedWithLabel(false)
            ->collapsible()
            ->getKeyFromRecordUsing(function (Invoice $record): string {
                return Fr0564ReportBuilder::partner($record)[0] ?? '—';
            })
            ->getTitleFromRecordUsing(function (Invoice $record): string {
                $code = Fr0564ReportBuilder::partner($record)[0] ?? null;

                return filled($code) ? (string) $code : '—';
            })
            ->groupQueryUsing(fn ($query) => $query)
            ->orderQueryUsing(fn (Builder $query): Builder => $query->orderBy('invoice_date')->orderBy('id'))
            ->scopeQueryByKeyUsing(function (Builder $query, ?string $key): Builder {
                $ids = $this->periodInvoices()
                    ->filter(function (Invoice $invoice) use ($key): bool {
                        return (Fr0564ReportBuilder::partner($invoice)[0] ?? '—') === ($key ?? '—');
                    })
                    ->pluck('id')
                    ->all();

                return $ids === []
                    ? $query->whereRaw('0 = 1')
                    : $query->whereIn($query->getModel()->getQualifiedKeyName(), $ids);
            });
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function periodInvoices(): Collection
    {
        [$year, $month] = $this->selectedPeriod();

        return Fr0564ReportBuilder::invoices($year, $month);
    }

    /**
     * @return Collection<int, Invoice>
     */
    private function filteredPeriodInvoices(): Collection
    {
        $contactId = filled($this->data['contact_id'] ?? null) ? (int) $this->data['contact_id'] : null;
        $country = filled($this->data['country'] ?? null) ? (string) $this->data['country'] : null;
        $pvm = filled($this->data['vat_classificator'] ?? null) ? (string) $this->data['vat_classificator'] : null;

        return $this->periodInvoices()
            ->filter(function (Invoice $invoice) use ($contactId, $country, $pvm): bool {
                if ($contactId !== null && (int) $invoice->contact_id !== $contactId) {
                    return false;
                }

                if ($country !== null) {
                    $invoiceCountry = Fr0564ReportBuilder::partner($invoice)[0] ?? null;
                    if ($invoiceCountry !== $country) {
                        return false;
                    }
                }

                if ($pvm !== null) {
                    $vatRate = $invoice->vatRate;
                    $code = $vatRate instanceof VatRate
                        ? strtoupper(trim((string) $vatRate->classificator))
                        : '';
                    if ($code !== strtoupper($pvm)) {
                        return false;
                    }
                }

                return true;
            })
            ->values();
    }

    /**
     * @return array<int|string, string>
     */
    private function companyFilterOptions(): array
    {
        return $this->periodInvoices()
            ->filter(fn (Invoice $invoice): bool => $invoice->contact instanceof Contact)
            ->mapWithKeys(function (Invoice $invoice): array {
                $contact = $invoice->contact;
                $label = $contact instanceof Contact && filled($contact->company_name)
                    ? (string) $contact->company_name
                    : 'Contact #'.$invoice->contact_id;

                return [(int) $invoice->contact_id => $label];
            })
            ->sort()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function countryFilterOptions(): array
    {
        return $this->periodInvoices()
            ->map(fn (Invoice $invoice): ?string => Fr0564ReportBuilder::partner($invoice)[0])
            ->filter()
            ->unique()
            ->sort()
            ->mapWithKeys(fn (string $code): array => [$code => $code])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function pvmFilterOptions(): array
    {
        return $this->periodInvoices()
            ->map(function (Invoice $invoice): ?VatRate {
                $rate = $invoice->vatRate;

                return $rate instanceof VatRate ? $rate : null;
            })
            ->filter()
            ->unique(fn (VatRate $rate): string => (string) $rate->classificator)
            ->sortBy(fn (VatRate $rate): string => (string) $rate->classificator)
            ->mapWithKeys(fn (VatRate $rate): array => [
                (string) $rate->classificator => PvmReportBuilder::rateLabel($rate),
            ])
            ->all();
    }

    private function invoicesQuery(): Builder
    {
        $ids = $this->filteredPeriodInvoices()->pluck('id')->all();

        return Invoice::query()
            ->with(['contact', 'vatRate'])
            ->when(
                $ids === [],
                fn (Builder $query): Builder => $query->whereRaw('0 = 1'),
                fn (Builder $query): Builder => $query->whereIn($query->getModel()->getQualifiedKeyName(), $ids),
            );
    }

    protected function generatedReportDocumentTypeName(): string
    {
        return Fr0564ReportDocumentGenerator::DOCUMENT_TYPE_NAME;
    }

    protected function generatedReportPeriodDate(): ?Carbon
    {
        [$year, $month] = $this->selectedPeriod();

        return Carbon::create($year, $month, 1)->endOfMonth();
    }
}
