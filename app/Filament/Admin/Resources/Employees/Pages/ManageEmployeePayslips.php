<?php

namespace App\Filament\Admin\Resources\Employees\Pages;

use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Services\EmployeePayslipDocumentGenerator;
use App\Services\EmployeePayslipPdfGenerator;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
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

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['payslipDocument', 'payslipEnDocument', 'payslipSentBy']))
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
                Tables\Columns\TextColumn::make('payslip_lt')
                    ->label('LT')
                    ->state(fn (EmployeeMonthlyPayment $record): HtmlString => self::documentLink($record->payslipDocument, 'LT'))
                    ->html(),
                Tables\Columns\TextColumn::make('payslip_en')
                    ->label('EN')
                    ->state(fn (EmployeeMonthlyPayment $record): HtmlString => self::documentLink($record->payslipEnDocument, 'EN'))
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
                        'langs' => EmployeePayslipDocumentGenerator::LANGS,
                    ])
                    ->schema([
                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->required()
                            ->helperText('Defaults to the personal email (company email if personal is empty).'),
                        CheckboxList::make('langs')
                            ->label('Attach')
                            ->options([
                                EmployeePayslipPdfGenerator::LANG_LT => 'Lithuanian (LT)',
                                EmployeePayslipPdfGenerator::LANG_EN => 'English (EN)',
                            ])
                            ->required()
                            ->columns(2),
                    ])
                    ->action(function (EmployeeMonthlyPayment $record, array $data): void {
                        try {
                            $result = EmployeePayslipDocumentGenerator::send(
                                $record,
                                (string) $data['email'],
                                array_values((array) $data['langs']),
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
                        ->label(fn (EmployeeMonthlyPayment $record): string => filled($record->payslip_document_id) && filled($record->payslip_en_document_id)
                            ? 'Regenerate LT + EN'
                            : 'Generate LT + EN')
                        ->icon('heroicon-o-arrow-path')
                        ->requiresConfirmation()
                        ->modalDescription('The PDFs are rebuilt from the payment and stored in Documents / SharePoint. Nothing is emailed.')
                        ->action(function (EmployeeMonthlyPayment $record): void {
                            try {
                                EmployeePayslipDocumentGenerator::createForPayment(
                                    $record,
                                    email: false,
                                    forceRegenerate: filled($record->payslip_document_id) && filled($record->payslip_en_document_id),
                                );
                            } catch (Throwable $e) {
                                report($e);
                                Notification::make()->title('Payslip generation failed')->body($e->getMessage())->danger()->send();

                                return;
                            }

                            Notification::make()->title('Payslip PDFs saved (LT + EN)')->success()->send();
                        }),
                ]),
            ])
            ->toolbarActions([
                Action::make('generateMissing')
                    ->label('Generate missing')
                    ->icon('heroicon-o-document-plus')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription('Creates LT and EN payslips for every month that is missing one. Nothing is emailed.')
                    ->action(function (): void {
                        $ok = 0;
                        $failed = [];

                        $payments = EmployeeMonthlyPayment::query()
                            ->where('employee_id', $this->employee()->getKey())
                            ->where(fn (Builder $query): Builder => $query->whereNull('payslip_document_id')->orWhereNull('payslip_en_document_id'))
                            ->orderBy('payment_date')
                            ->get();

                        foreach ($payments as $payment) {
                            try {
                                EmployeePayslipDocumentGenerator::createForPayment($payment, email: false);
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
            .e($label).' PDF</a>'
        );
    }
}
