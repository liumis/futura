<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Pages\Concerns\ShowsGeneratedReportFiles;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Services\BankStatements\BankStatementDocumentMatcher;
use App\Services\SamReportBuilder;
use App\Services\SamReportDocumentGenerator;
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
 * @property-read Schema $form
 */
class ReportsSam extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;
    use ShowsGeneratedReportFiles;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?string $navigationLabel = 'SAM report';

    protected static ?string $title = 'SAM report';

    protected static ?string $slug = 'sam-report';

    protected static string|UnitEnum|null $navigationGroup = 'Employees & contracts';

    protected static ?string $navigationParentItem = 'Reports';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.admin.pages.reports-sam';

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
                    ->label('Person')
                    ->options(fn (): array => $this->employeeFilterOptions())
                    ->searchable()
                    ->preload()
                    ->placeholder('All people')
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
                    ->getStateUsing(function (EmployeeMonthlyPayment $record): string {
                        $employee = $record->employee;

                        return $employee instanceof Employee
                            ? ($employee->fullName() ?: '—')
                            : '—';
                    })
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('employee', function (Builder $employeeQuery) use ($search): void {
                            $employeeQuery
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('surname', 'like', '%'.$search.'%');
                        });
                    }),

                Tables\Columns\TextColumn::make('payment_date')
                    ->label('Salary date')
                    ->getStateUsing(function (EmployeeMonthlyPayment $record): ?string {
                        return SamReportBuilder::salaryReportDate($record)?->toDateString();
                    })
                    ->date(),

                Tables\Columns\TextColumn::make('gross_amount')
                    ->label('Gross')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('sodra_employee_amount')
                    ->label('Sodra (employee)')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('sodra_employer_amount')
                    ->label('Sodra (employer)')
                    ->money(Money::currency())
                    ->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money(Money::currency())->label('Total')),

                Tables\Columns\TextColumn::make('sodra_total')
                    ->label('Sodra total')
                    ->getStateUsing(fn (EmployeeMonthlyPayment $record): float => round(
                        (float) ($record->sodra_employee_amount ?? 0) + (float) ($record->sodra_employer_amount ?? 0),
                        2,
                    ))
                    ->money(Money::currency())
                    ->alignEnd(),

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
            ->modalHeading('Generate SAM declaration')
            ->modalDescription(function (): string {
                $report = $this->report();

                return sprintf(
                    'Save a branded SAM PDF for %s (Sodra total %s) to Documents and SharePoint?',
                    $report['period_label'],
                    $report['sodra_total_label'],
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
            $document = SamReportDocumentGenerator::create($year, $month, auth()->user());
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

        return SamReportBuilder::build($year, $month);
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

        $employeeIds = SamReportBuilder::payments($year, $month)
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

        $ids = SamReportBuilder::payments($year, $month)
            ->when(
                $employeeId !== null,
                fn ($rows) => $rows->where('employee_id', $employeeId),
            )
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
        return SamReportDocumentGenerator::DOCUMENT_TYPE_NAME;
    }

    protected function generatedReportPeriodDate(): ?Carbon
    {
        [$year, $month] = $this->selectedPeriod();

        return Carbon::create($year, $month, 1)->endOfMonth();
    }
}
