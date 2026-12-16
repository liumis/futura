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
use App\Services\PayslipEmailTemplate;
use App\Services\WorkTimeTimesheetPdfGenerator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
            Action::make('editPayslipEmailTemplate')
                ->label('Email template')
                ->icon('heroicon-o-envelope')
                ->color('gray')
                ->modalHeading('Payslip email template')
                ->modalDescription('Default subject and body used when sending payslips. Placeholders: {employee_name}, {period}, {company_name}, {name_suffix}, {lt_period}, {en_period}.')
                ->modalSubmitActionLabel('Save template')
                ->fillForm(function (): array {
                    $template = PayslipEmailTemplate::ensure();

                    return [
                        'subject' => (string) ($template->subject ?: PayslipEmailTemplate::DEFAULT_SUBJECT),
                        'text' => (string) ($template->text ?: PayslipEmailTemplate::defaultBody()),
                    ];
                })
                ->schema([
                    TextInput::make('subject')
                        ->label('Subject')
                        ->required()
                        ->maxLength(255),
                    Textarea::make('text')
                        ->label('Body')
                        ->rows(14)
                        ->required()
                        ->columnSpanFull(),
                ])
                ->action(function (array $data): void {
                    $template = PayslipEmailTemplate::ensure();
                    $template->forceFill([
                        'subject' => trim((string) ($data['subject'] ?? '')),
                        'text' => trim((string) ($data['text'] ?? '')),
                    ])->save();

                    Notification::make()
                        ->title('Payslip email template saved')
                        ->success()
                        ->send();
                }),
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
                    ->label('Payslip')
                    ->state(fn (EmployeeMonthlyPayment $record): HtmlString => self::documentLink($record->payslipDocument))
                    ->html(),
                Tables\Columns\TextColumn::make('payslip_send_status')
                    ->label('Email status')
                    ->state(fn (EmployeeMonthlyPayment $record): string => $record->payslipStatusLabel())
                    ->badge()
                    ->color(fn (EmployeeMonthlyPayment $record): string => $record->payslipStatusColor())
                    ->description(function (EmployeeMonthlyPayment $record): ?string {
                        if ($record->payslip_send_status === 'sent' && filled($record->payslip_sent_at)) {
                            return Carbon::parse((string) $record->payslip_sent_at)->format('Y-m-d H:i');
                        }

                        if (in_array($record->payslip_send_status, ['failed', 'blocked'], true)) {
                            return filled($record->payslip_send_error)
                                ? \Illuminate\Support\Str::limit((string) $record->payslip_send_error, 80)
                                : (filled($record->payslip_sent_at)
                                    ? Carbon::parse((string) $record->payslip_sent_at)->format('Y-m-d H:i')
                                    : null);
                        }

                        return null;
                    })
                    ->tooltip(fn (EmployeeMonthlyPayment $record): ?string => $record->payslip_send_error),
                Tables\Columns\TextColumn::make('payslip_sent_to')
                    ->label('Sent to')
                    ->description(fn (EmployeeMonthlyPayment $record): ?string => $record->payslipSentBy?->fullName() ?: $record->payslipSentBy?->email)
                    ->placeholder('—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('payslip_generated_at')
                    ->label('Generated')
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('sendPayslip')
                    ->label('Send')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('primary')
                    ->modalHeading(fn (EmployeeMonthlyPayment $record): string => 'Send payslip '.EmployeePayslipDocumentGenerator::period($record))
                    ->modalDescription('Review subject and body before sending. The bilingual LT/EN PDF is attached.')
                    ->modalSubmitActionLabel('Send')
                    ->modalWidth('3xl')
                    ->fillForm(function (EmployeeMonthlyPayment $record): array {
                        $employee = $this->employee();
                        $period = EmployeePayslipDocumentGenerator::period($record);
                        $rendered = PayslipEmailTemplate::render($employee->fullName() ?: 'employee', $period);

                        return [
                            'email' => EmployeePayslipDocumentGenerator::defaultRecipient($employee),
                            'subject' => $rendered['subject'],
                            'body' => $rendered['body'],
                        ];
                    })
                    ->schema([
                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->required()
                            ->helperText('Defaults to the personal email (company email if personal is empty).'),
                        TextInput::make('subject')
                            ->label('Subject')
                            ->required()
                            ->live(onBlur: true)
                            ->maxLength(255),
                        Textarea::make('body')
                            ->label('Message')
                            ->rows(12)
                            ->required()
                            ->live(onBlur: true)
                            ->columnSpanFull(),
                        Placeholder::make('payslip_link')
                            ->label('Payslip PDF')
                            ->content(fn (EmployeeMonthlyPayment $record): HtmlString => self::documentLink($record->payslipDocument)),
                        Placeholder::make('email_preview')
                            ->label('Preview')
                            ->content(function (Get $get): HtmlString {
                                $subject = trim((string) $get('subject'));
                                $body = trim((string) $get('body'));

                                return new HtmlString(
                                    '<div class="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm dark:border-gray-700 dark:bg-gray-900">'
                                    .'<div><span class="font-medium text-gray-500 dark:text-gray-400">Subject:</span> '
                                    .'<span class="text-gray-950 dark:text-white">'.e($subject !== '' ? $subject : '—').'</span></div>'
                                    .'<pre class="whitespace-pre-wrap font-sans text-gray-800 dark:text-gray-200">'.e($body !== '' ? $body : '—').'</pre>'
                                    .'</div>'
                                );
                            })
                            ->columnSpanFull(),
                    ])
                    ->action(function (EmployeeMonthlyPayment $record, array $data): void {
                        try {
                            $result = EmployeePayslipDocumentGenerator::send(
                                $record,
                                (string) $data['email'],
                                subject: (string) ($data['subject'] ?? ''),
                                body: (string) ($data['body'] ?? ''),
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

    private static function documentLink(?Document $document): HtmlString
    {
        if (! $document instanceof Document) {
            return new HtmlString('<span class="text-gray-400">—</span>');
        }

        $url = $document->displayFileUrl();
        if (blank($url)) {
            return new HtmlString('<span class="text-gray-400">PDF (no file)</span>');
        }

        return new HtmlString(
            '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" '
            .'class="inline-flex items-center gap-1.5 rounded-md border border-gray-200 bg-white px-2 py-1 text-xs font-medium text-gray-700 shadow-sm hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700" '
            .'title="Open payslip PDF">'
            .'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-danger-600 dark:text-danger-400" aria-hidden="true">'
            .'<path fill-rule="evenodd" d="M4.5 2A1.5 1.5 0 0 0 3 3.5v13A1.5 1.5 0 0 0 4.5 18h11a1.5 1.5 0 0 0 1.5-1.5V7.621a1.5 1.5 0 0 0-.44-1.06l-3.12-3.122A1.5 1.5 0 0 0 12.378 3H4.5Zm4.75 6.75a.75.75 0 0 0-1.5 0v2.69l-.72-.72a.75.75 0 0 0-1.06 1.06l2 2a.75.75 0 0 0 1.06 0l2-2a.75.75 0 1 0-1.06-1.06l-.72.72V8.75Z" clip-rule="evenodd" />'
            .'</svg>'
            .'<span>Download PDF</span>'
            .'</a>'
        );
    }
}
