<?php

namespace App\Filament\Admin\Resources\Employees\Pages;

use App\Enums\EmployeeMonthlyPaymentStatus;
use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Services\EmployeePayslipDocumentGenerator;
use App\Services\LithuanianPayrollCalculator;
use App\Services\MonthlyAttendancePay;
use App\Services\WorkTimeTimesheetPdfGenerator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * @extends ManageRelatedRecords<Employee>
 */
class ManageEmployeePayslips extends ManageRelatedRecords
{
    protected static string $resource = EmployeeResource::class;

    protected static string $relationship = 'monthlyPayments';

    protected static ?string $navigationLabel = 'Payslips';

    protected static ?string $breadcrumb = 'Payslips';

    public static function canAccess(array $parameters = []): bool
    {
        return EmployeeResource::canViewAny();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Payslips — '.$this->employee()->fullName();
    }

    private function employee(): Employee
    {
        $record = $this->getRecord();
        if (! $record instanceof Employee) {
            throw new \RuntimeException('Payslips page requires an employee.');
        }

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newPayment')
                ->label('New payment')
                ->icon('heroicon-o-plus')
                ->modalHeading('New payment')
                ->modalDescription('Calculated from the work schedule (working days and hours) and confirmed leave already entered for that month.')
                ->modalSubmitActionLabel('Create payment')
                ->fillForm(fn (): array => [
                    'month' => $this->defaultNewPaymentMonth(),
                ])
                ->schema([
                    Select::make('month')
                        ->label('Month')
                        ->options(WorkTimeTimesheetPdfGenerator::monthSelectOptions())
                        ->required()
                        ->native(false)
                        ->searchable()
                        ->live(),
                    Placeholder::make('breakdown')
                        ->label('Calculation')
                        ->content(function (Get $get): HtmlString {
                            $month = (string) $get('month');
                            if (! preg_match('/^(\d{4})-(\d{2})$/', $month, $matches)) {
                                return new HtmlString('Choose a month.');
                            }

                            return new HtmlString($this->paymentPreviewHtml((int) $matches[1], (int) $matches[2]));
                        }),
                ])
                ->action(function (array $data): void {
                    $month = (string) ($data['month'] ?? '');
                    if (! preg_match('/^(\d{4})-(\d{2})$/', $month, $matches)) {
                        return;
                    }

                    $created = $this->createPaymentFromAttendance((int) $matches[1], (int) $matches[2]);
                    if ($created === null) {
                        return;
                    }

                    Notification::make()
                        ->title('Payment created for '.$month)
                        ->body($created)
                        ->success()
                        ->send();
                }),
        ];
    }

    private function defaultNewPaymentMonth(): string
    {
        $latest = EmployeeMonthlyPayment::query()
            ->where('employee_id', $this->employee()->getKey())
            ->orderByDesc('payment_date')
            ->value('payment_date');

        $month = $latest !== null
            ? Carbon::parse((string) $latest)->startOfMonth()->addMonth()
            : now()->startOfMonth();

        if ($month->greaterThan(now()->startOfMonth())) {
            $month = now()->startOfMonth();
        }

        return $month->format('Y-m');
    }

    private function paymentPreviewHtml(int $year, int $month): string
    {
        $existing = $this->paymentForMonth($year, $month);
        if ($existing instanceof EmployeeMonthlyPayment) {
            return 'A payment for this month already exists (gross '
                .e(number_format((float) $existing->gross_amount, 2, '.', ''))
                .').';
        }

        $pay = MonthlyAttendancePay::forEmployee($this->employee(), $year, $month);
        $tax = app(LithuanianPayrollCalculator::class)->calculate(
            round($pay['base_salary'] + (float) ($pay['bonus'] ?? 0), 2),
            $this->employee(),
            year: $year,
        );

        $lines = [
            e($pay['summary']),
            'Gross '.number_format($tax['gross'], 2, '.', '').' · net '.number_format($tax['net'], 2, '.', ''),
        ];

        if ($pay['bonus'] !== null) {
            $lines[] = 'Bonus '.number_format($pay['bonus'], 2, '.', '');
        }

        return implode('<br>', $lines);
    }

    private function createPaymentFromAttendance(int $year, int $month): ?string
    {
        if ($this->paymentForMonth($year, $month) instanceof EmployeeMonthlyPayment) {
            Notification::make()
                ->title('A payment for this month already exists')
                ->warning()
                ->send();

            return null;
        }

        $employee = $this->employee();
        $pay = MonthlyAttendancePay::forEmployee($employee, $year, $month);
        $paymentDate = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();
        $bonus = $pay['bonus'];
        $calculator = app(LithuanianPayrollCalculator::class);
        $gross = round($pay['base_salary'] + (float) ($bonus ?? 0), 2);
        $tax = $calculator->calculate($gross, $employee, year: $year);

        EmployeeMonthlyPayment::query()->create([
            'employee_id' => $employee->getKey(),
            'payment_date' => $paymentDate,
            'base_salary' => $pay['base_salary'],
            'bonus_payment' => $bonus,
            'comment' => $pay['summary'],
            'status' => EmployeeMonthlyPaymentStatus::Open,
            'is_paid' => false,
            'gross_amount' => $tax['gross'],
            'npd_amount' => $tax['npd'],
            'sodra_employee_amount' => $tax['sodra_employee'],
            'sodra_employer_amount' => $tax['sodra_employer'],
            'gpm_amount' => $tax['gpm'],
            'net_amount' => $tax['net'],
        ]);

        return $pay['summary'];
    }

    private function paymentForMonth(int $year, int $month): ?EmployeeMonthlyPayment
    {
        $payment = EmployeeMonthlyPayment::query()
            ->where('employee_id', $this->employee()->getKey())
            ->whereYear('payment_date', $year)
            ->whereMonth('payment_date', $month)
            ->first();

        return $payment instanceof EmployeeMonthlyPayment ? $payment : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['payslipDocument', 'payslipSentBy']))
            ->defaultSort('payment_date', 'desc')
            ->paginated([12, 24, 'all'])
            ->defaultPaginationPageOption(12)
            ->columns([
                Tables\Columns\TextColumn::make('payment_date')
                    ->label('Period')
                    ->date('Y-m')
                    ->sortable(),
                Tables\Columns\TextColumn::make('gross_amount')
                    ->label('Gross')
                    ->numeric(2)
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('net_amount')
                    ->label('Net')
                    ->numeric(2)
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('payslip')
                    ->label('PDF')
                    ->state(fn (EmployeeMonthlyPayment $record): HtmlString => self::documentLink($record->payslipDocument, 'PDF'))
                    ->html(),
                Tables\Columns\TextColumn::make('payslip_generated_at')
                    ->label('Generated')
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('payslip_send_status')
                    ->label('Status')
                    ->state(fn (EmployeeMonthlyPayment $record): string => $record->payslipStatusLabel())
                    ->badge()
                    ->color(fn (EmployeeMonthlyPayment $record): string => $record->payslipStatusColor())
                    ->tooltip(fn (EmployeeMonthlyPayment $record): ?string => $record->payslip_send_error),
                Tables\Columns\TextColumn::make('payslip_sent_at')
                    ->label('Sent')
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('payslip_sent_to')
                    ->label('Sent to')
                    ->description(fn (EmployeeMonthlyPayment $record): ?string => $record->payslipSentBy?->fullName() ?: $record->payslipSentBy?->email)
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('sendPayslip')
                    ->label('Send')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('primary')
                    ->modalHeading(fn (EmployeeMonthlyPayment $record): string => 'Send payslip '.EmployeePayslipDocumentGenerator::period($record))
                    ->modalSubmitActionLabel('Send')
                    ->fillForm(fn (): array => [
                        'email' => EmployeePayslipDocumentGenerator::defaultRecipient($this->employee()),
                    ])
                    ->schema([
                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->required()
                            ->helperText('Defaults to the personal email (company email if personal is empty). The attached PDF is bilingual (LT / EN).'),
                    ])
                    ->action(function (EmployeeMonthlyPayment $record, array $data): void {
                        try {
                            $result = EmployeePayslipDocumentGenerator::send(
                                $record,
                                (string) $data['email'],
                            );
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title('Payslip not sent')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        $notification = Notification::make()
                            ->title($result['sent'] ? 'Payslip sent to '.$data['email'] : 'Payslip not sent')
                            ->body($result['message']);
                        ($result['sent'] ? $notification->success() : $notification->warning())->send();
                    }),
                ActionGroup::make([
                    Action::make('generatePayslip')
                        ->label(fn (EmployeeMonthlyPayment $record): string => filled($record->payslip_document_id)
                            ? 'Regenerate'
                            : 'Generate')
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->modalDescription('Rebuilds this month as one bilingual LT/EN PDF and removes a separate English file if it is still linked. Nothing is emailed.')
                        ->action(function (EmployeeMonthlyPayment $record): void {
                            try {
                                EmployeePayslipDocumentGenerator::createForPayment(
                                    $record,
                                    email: false,
                                    forceRegenerate: filled($record->payslip_document_id),
                                );
                            } catch (Throwable $e) {
                                report($e);
                                Notification::make()->title('Payslip generation failed')->body($e->getMessage())->danger()->send();

                                return;
                            }

                            Notification::make()->title('Bilingual payslip saved')->success()->send();
                        }),
                ]),
            ])
            ->toolbarActions([
                Action::make('regenerateAll')
                    ->label('Regenerate all')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Rebuilds every month as one bilingual LT/EN PDF and removes separate English files. Nothing is emailed.')
                    ->action(function (): void {
                        $ok = 0;
                        $failed = [];

                        $payments = EmployeeMonthlyPayment::query()
                            ->where('employee_id', $this->employee()->getKey())
                            ->orderBy('payment_date')
                            ->get();

                        foreach ($payments as $payment) {
                            try {
                                EmployeePayslipDocumentGenerator::createForPayment($payment, email: false, forceRegenerate: true);
                                $ok++;
                            } catch (Throwable $e) {
                                report($e);
                                $failed[] = (EmployeePayslipDocumentGenerator::period($payment) ?: '#'.$payment->getKey()).': '.$e->getMessage();
                            }
                        }

                        $notification = Notification::make()
                            ->title($ok.' payslip month(s) generated')
                            ->body($failed !== [] ? implode("\n", $failed) : null);
                        ($failed !== [] ? $notification->warning() : $notification->success())->send();
                    }),
            ])
            ->emptyStateHeading('No monthly payments yet');
    }

    private static function documentLink(?Document $document, string $label): HtmlString
    {
        if (! $document instanceof Document) {
            return new HtmlString('<span class="text-gray-400">—</span>');
        }

        $url = $document->displayFileUrl();
        if (blank($url)) {
            return new HtmlString(e($label).' <span class="text-gray-400">(no file)</span>');
        }

        return new HtmlString(
            '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" class="text-primary-600 hover:underline dark:text-primary-400">'
            .e($label).'</a>'
        );
    }
}
