<?php

namespace App\Filament\Admin\Resources\WorkSchedules\Pages;

use App\Enums\EmployeeStatus;
use App\Filament\Admin\Resources\WorkSchedules\WorkScheduleResource;
use App\Models\Employee;
use App\Services\ActivityLogger;
use App\Services\WorkScheduleAutoFiller;
use App\Services\WorkTimeTimesheetPdfGenerator;
use Filament\Actions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use App\Filament\Admin\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;

class ListWorkSchedules extends ListRecords
{
    protected static string $resource = WorkScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('backfillSchedules')
                ->label('Fill missing schedules')
                ->icon('heroicon-o-calendar-days')
                ->color('gray')
                ->modalHeading('Fill missing work schedules')
                ->modalDescription('Creates months from the rules used on Create (weekends + LT holidays off, hours from working-time %). Only empty days are filled — existing days are kept. Holidays never get working hours.')
                ->modalSubmitActionLabel('Fill')
                ->modalWidth('md')
                ->fillForm(function (): array {
                    $employeeId = (int) ($this->tableFilters['employee_id']['value'] ?? 0);

                    return [
                        'from' => substr(WorkScheduleAutoFiller::HISTORY_START, 0, 7),
                        'to' => now()->format('Y-m'),
                        'employee_id' => $employeeId > 0 ? $employeeId : null,
                    ];
                })
                ->form([
                    Select::make('from')
                        ->label('From month')
                        ->options(fn (): array => self::backfillMonthOptions())
                        ->default(substr(WorkScheduleAutoFiller::HISTORY_START, 0, 7))
                        ->required()
                        ->native(false),
                    Select::make('to')
                        ->label('To month')
                        ->options(fn (): array => self::backfillMonthOptions())
                        ->default(now()->format('Y-m'))
                        ->required()
                        ->native(false),
                    Select::make('employee_id')
                        ->label('Employee')
                        ->placeholder('All active employees')
                        ->options(fn (): array => self::employeeOptions(activeOnly: true))
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->nullable(),
                ])
                ->action(function (array $data): void {
                    $from = Carbon::createFromFormat('Y-m', (string) ($data['from'] ?? ''))->startOfMonth();
                    $to = Carbon::createFromFormat('Y-m', (string) ($data['to'] ?? ''))->startOfMonth();
                    $employeeId = filled($data['employee_id'] ?? null) ? (int) $data['employee_id'] : null;

                    if ($to->lt($from)) {
                        Notification::make()
                            ->title('Invalid range')
                            ->body('“To” must be on or after “From”.')
                            ->warning()
                            ->send();

                        return;
                    }

                    $stats = WorkScheduleAutoFiller::backfill(
                        $from,
                        $to,
                        $employeeId !== null ? [$employeeId] : null,
                        onlyEmptyDays: true,
                    );

                    Notification::make()
                        ->title('Schedules filled')
                        ->body(sprintf(
                            '%d schedule(s) created, %d empty day(s) added (%d employee(s), %d month(s) touched).',
                            $stats['schedules_created'],
                            $stats['entries_created'],
                            $stats['employees'],
                            $stats['months_touched'],
                        ))
                        ->success()
                        ->send();
                }),
            Actions\Action::make('timesheetPdf')
                ->label('Timesheet PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->modalHeading('Generate timesheet')
                ->modalDescription('Select a month and employees. The PDF follows the Lithuanian monthly working-time register.')
                ->modalSubmitActionLabel('Generate PDF')
                ->modalWidth('lg')
                ->fillForm(fn (): array => [
                    'month' => now()->format('Y-m'),
                    'select_all' => false,
                    'employee_ids' => [],
                ])
                ->form([
                    Select::make('month')
                        ->label('Month')
                        ->options(fn (): array => WorkTimeTimesheetPdfGenerator::monthSelectOptions())
                        ->default(now()->format('Y-m'))
                        ->required()
                        ->native(false)
                        ->searchable(),

                    Checkbox::make('select_all')
                        ->label('Select all employees')
                        ->live()
                        ->afterStateUpdated(function (bool $state, Set $set): void {
                            $set('employee_ids', $state ? self::employeeIds() : []);
                        }),

                    Select::make('employee_ids')
                        ->label('Employees')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->required()
                        ->options(fn (): array => self::employeeOptions())
                        ->live()
                        ->afterStateUpdated(function (?array $state, Set $set): void {
                            $selected = collect($state ?? [])->map(fn ($id): int => (int) $id)->all();
                            $all = self::employeeIds();
                            $set('select_all', $all !== [] && count($selected) === count($all));
                        }),
                ])
                ->action(function (array $data) {
                    $monthKey = (string) ($data['month'] ?? '');
                    $parts = explode('-', $monthKey);
                    $year = (int) ($parts[0] ?? 0);
                    $month = (int) ($parts[1] ?? 0);
                    $employeeIds = collect($data['employee_ids'] ?? [])
                        ->map(fn ($id): int => (int) $id)
                        ->filter(fn (int $id): bool => $id > 0)
                        ->unique()
                        ->values()
                        ->all();

                    if ($year < 2000 || $month < 1 || $month > 12 || $employeeIds === []) {
                        Notification::make()
                            ->title('Select a month and at least one employee')
                            ->warning()
                            ->send();

                        return;
                    }

                    $binary = WorkTimeTimesheetPdfGenerator::generate($year, $month, $employeeIds);
                    $filename = sprintf('darbo-laiko-ziniarastis-%04d-%02d.pdf', $year, $month);

                    ActivityLogger::logReportDownloaded('Work time timesheet PDF', 'pdf', null, [
                        'year' => $year,
                        'month' => $month,
                        'employee_ids' => $employeeIds,
                        'employee_count' => count($employeeIds),
                        'file_name' => $filename,
                    ]);

                    return response()->streamDownload(function () use ($binary): void {
                        echo $binary;
                    }, $filename, [
                        'Content-Type' => 'application/pdf',
                    ]);
                }),
            Actions\CreateAction::make(),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected static function backfillMonthOptions(): array
    {
        return WorkScheduleAutoFiller::monthRange(
            Carbon::parse(WorkScheduleAutoFiller::HISTORY_START),
            now()->addMonths(3),
        )->mapWithKeys(fn (array $month): array => [
            sprintf('%04d-%02d', $month['year'], $month['month']) => $month['label'],
        ])->all();
    }

    /**
     * @return array<int, string>
     */
    protected static function employeeOptions(bool $activeOnly = false): array
    {
        $query = Employee::query()
            ->orderBy('surname')
            ->orderBy('name');

        if ($activeOnly) {
            $query->where('status', EmployeeStatus::Active);
        }

        return $query
            ->get()
            ->mapWithKeys(fn (Employee $employee): array => [
                $employee->id => $employee->fullName(),
            ])
            ->all();
    }

    /**
     * @return list<int>
     */
    protected static function employeeIds(): array
    {
        return Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->orderBy('surname')
            ->orderBy('name')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }
}
