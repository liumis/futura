<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Pages\Concerns\ShowsGeneratedReportFiles;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Services\PayrollAccrualJournalDocumentGenerator;
use App\Services\PayrollAccrualJournalPdfGenerator;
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

/**
 * Darbo užmokesčio priskaitymo žiniaraštis (DU) — same layout as the Excel journal.
 *
 * @property-read Schema $form
 */
class ReportsDu extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;
    use ShowsGeneratedReportFiles;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'DU report';

    protected static ?string $title = 'DU report';

    protected static ?string $slug = 'du-report';

    protected static string|UnitEnum|null $navigationGroup = 'Employees & contracts';

    protected static ?string $navigationParentItem = 'Reports';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.admin.pages.reports-du';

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
            'employee_id' => null,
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
                    ->live()
                    ->afterStateUpdated(fn ($set) => $set('employee_id', null)),

                Select::make('employee_id')
                    ->label('Employee')
                    ->options(fn (): array => $this->employeeFilterOptions())
                    ->searchable()
                    ->preload()
                    ->placeholder('All employees')
                    ->native(false)
                    ->live(),
            ])
            ->columns(3);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->paymentsQuery())
            ->columns([
                Tables\Columns\TextColumn::make('employee_name')
                    ->label('Employee')
                    ->getStateUsing(fn (EmployeeMonthlyPayment $record): string => $record->employee?->fullName() ?: '—')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('employee', function (Builder $employeeQuery) use ($search): void {
                            $employeeQuery
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('surname', 'like', '%'.$search.'%');
                        });
                    }),

                Tables\Columns\TextColumn::make('position')
                    ->label('Position')
                    ->getStateUsing(fn (EmployeeMonthlyPayment $record): string => $record->employee?->positionLabel() ?: '—'),

                Tables\Columns\TextColumn::make('payment_date')
                    ->label('Payment date')
                    ->date()
                    ->sortable(),

                Tables\Columns\TextColumn::make('base_salary')
                    ->label('Accrued (work days)')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('bonus_payment')
                    ->label('Bonus')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('gross_amount')
                    ->label('Gross')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('npd_amount')
                    ->label('NPD')
                    ->money(Money::currency())
                    ->alignEnd(),

                Tables\Columns\TextColumn::make('gpm_amount')
                    ->label('GPM')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('sodra_employee_amount')
                    ->label('VSD + PSD')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('sodra_employer_amount')
                    ->label('Employer VSD')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('net_amount')
                    ->label('Net (to pay)')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state?->label() ?? (string) $state),
            ])
            ->defaultSort('payment_date')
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
            ->modalHeading('Generate DU journal')
            ->modalDescription(function (): string {
                $report = $this->report();

                return sprintf(
                    'Save Darbo užmokesčio priskaitymo žiniaraštis for %s (%d payment(s), gross %s) to Documents and SharePoint?',
                    $report['period_label'],
                    $report['payment_count'],
                    $report['gross_label'],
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
        $employeeId = filled($this->data['employee_id'] ?? null) ? (int) $this->data['employee_id'] : null;

        try {
            $document = PayrollAccrualJournalDocumentGenerator::createForMonth(
                $year,
                $month,
                null,
                auth()->user(),
                $employeeId,
            );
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
     * @return array{
     *     period_label: string,
     *     company_name: string,
     *     company_id: ?string,
     *     payment_count: int,
     *     gross_label: string,
     *     net_label: string,
     *     gpm_label: string,
     *     sodra_employer_label: string,
     * }
     */
    public function report(): array
    {
        [$year, $month] = $this->selectedPeriod();
        $employeeId = filled($this->data['employee_id'] ?? null) ? (int) $this->data['employee_id'] : null;
        $payments = PayrollAccrualJournalDocumentGenerator::paymentsForMonth($year, $month, $employeeId);

        $periodLabel = sprintf(
            '%d m. %s mėn.',
            $year,
            PayrollAccrualJournalPdfGenerator::MONTH_NAMES_GENITIVE_LT[$month] ?? Carbon::create($year, $month, 1)->format('F'),
        );

        $gross = round((float) $payments->sum(fn (EmployeeMonthlyPayment $p): float => (float) ($p->gross_amount ?? 0)), 2);
        $net = round((float) $payments->sum(fn (EmployeeMonthlyPayment $p): float => (float) ($p->net_amount ?? 0)), 2);
        $gpm = round((float) $payments->sum(fn (EmployeeMonthlyPayment $p): float => (float) ($p->gpm_amount ?? 0)), 2);
        $employerSodra = round((float) $payments->sum(fn (EmployeeMonthlyPayment $p): float => (float) ($p->sodra_employer_amount ?? 0)), 2);

        $companyName = '—';
        $companyId = null;
        if ($payments->isNotEmpty()) {
            $payload = PayrollAccrualJournalPdfGenerator::build($payments, $year, $month);
            $companyName = (string) ($payload['companyName'] ?? '—');
            $companyId = $payload['companyId'] ?? null;
        }

        return [
            'period_label' => $periodLabel,
            'company_name' => $companyName,
            'company_id' => $companyId,
            'payment_count' => $payments->count(),
            'gross_label' => number_format($gross, 2, ',', ' '),
            'net_label' => number_format($net, 2, ',', ' '),
            'gpm_label' => number_format($gpm, 2, ',', ' '),
            'sodra_employer_label' => number_format($employerSodra, 2, ',', ' '),
        ];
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

    /**
     * @return array<int, string>
     */
    private function employeeFilterOptions(): array
    {
        [$year, $month] = $this->selectedPeriod();

        $employeeIds = PayrollAccrualJournalDocumentGenerator::paymentsForMonth($year, $month)
            ->pluck('employee_id')
            ->filter()
            ->unique()
            ->all();

        if ($employeeIds === []) {
            return [];
        }

        return Employee::query()
            ->whereIn('id', $employeeIds)
            ->orderBy('surname')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Employee $employee): array => [
                (int) $employee->getKey() => $employee->fullName() ?: ('Employee #'.$employee->getKey()),
            ])
            ->all();
    }

    private function paymentsQuery(): Builder
    {
        [$year, $month] = $this->selectedPeriod();
        $employeeId = filled($this->data['employee_id'] ?? null) ? (int) $this->data['employee_id'] : null;

        $ids = PayrollAccrualJournalDocumentGenerator::paymentsForMonth($year, $month, $employeeId)
            ->pluck('id')
            ->all();

        return EmployeeMonthlyPayment::query()
            ->with('employee')
            ->when(
                $ids === [],
                fn (Builder $query): Builder => $query->whereRaw('0 = 1'),
                fn (Builder $query): Builder => $query->whereIn($query->getModel()->getQualifiedKeyName(), $ids),
            );
    }

    protected function generatedReportDocumentTypeName(): string
    {
        return PayrollAccrualJournalDocumentGenerator::DOCUMENT_TYPE_NAME;
    }

    protected function generatedReportPeriodDate(): ?Carbon
    {
        [$year, $month] = $this->selectedPeriod();

        return Carbon::create($year, $month, 1)->endOfMonth();
    }
}
