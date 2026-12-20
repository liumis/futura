<?php

namespace App\Filament\Admin\Resources\Employees\Pages;

use App\Enums\DocumentSignatureMark;
use App\Filament\Admin\Concerns\HasDokobitSigningModal;
use App\Filament\Admin\Concerns\SelectsApprovingPersonsAfterStatus;
use App\Filament\Admin\Resources\Documents\DocumentApprovalForm;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Filament\Admin\Support\DokobitSigningUi;
use App\Filament\Admin\Support\EmployeeDocumentsList;
use App\Models\Document;
use App\Models\Employee;
use App\Models\User;
use App\Services\DocumentDokobitSigner;
use App\Services\DocumentWorkflow;
use App\Services\EmployeeDocumentMailer;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ManageEmployeeDocuments extends Page implements HasTable
{
    use HasDokobitSigningModal;
    use InteractsWithRecord;
    use InteractsWithTable;
    use SelectsApprovingPersonsAfterStatus;

    protected static string $resource = EmployeeResource::class;

    protected static ?string $navigationLabel = 'Documents';

    protected static ?string $breadcrumb = 'Documents';

    public ?string $previousUrl = null;

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        return EmployeeResource::canViewAny();
    }

    public static function shouldRegisterNavigation(array $parameters = []): bool
    {
        return false;
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->previousUrl = url()->previous();

        abort_unless(static::canAccess(['record' => $this->getRecord()]), 403);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Documents — '.$this->employee()->fullName();
    }

    /**
     * @return array<string>
     */
    public function getBreadcrumbs(): array
    {
        $employee = $this->employee();

        return [
            EmployeeResource::getUrl('index') => 'Employees',
            EmployeeResource::getUrl('edit', ['record' => $employee]) => $employee->fullName(),
            'Documents',
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->documentsQuery())
            ->columns([
                Tables\Columns\TextColumn::make('link_type')
                    ->label('Type')
                    ->state(fn (Document $record): string => $this->typeLabelFor($record)),
                Tables\Columns\TextColumn::make('document_date')
                    ->label('Date')
                    ->date('Y-m-d')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('name')
                    ->label('Document')
                    ->wrap(),
                Tables\Columns\TextColumn::make('signature')
                    ->label('Signature')
                    ->badge()
                    ->state(fn (Document $record): string => $record->signatureMark()->label())
                    ->color(fn (Document $record): string => $record->signatureMark()->color()),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('link_type')
                    ->label('Type')
                    ->options(fn (): array => $this->typeOptions())
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if (! is_string($value) || $value === '') {
                            return;
                        }

                        $ids = [];
                        foreach ($this->rows() as $row) {
                            if ($row['type_label'] === $value) {
                                $ids[] = $row['document_id'];
                            }
                        }

                        $query->whereIn('id', $ids !== [] ? $ids : [0]);
                    }),
                Tables\Filters\Filter::make('document_date')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from')
                            ->label('From')
                            ->native(false),
                        DatePicker::make('until')
                            ->label('Until')
                            ->native(false),
                    ])
                    ->columns(['default' => 2])
                    ->columnSpan(['default' => 2])
                    ->query(function (Builder $query, array $data): void {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;

                        if (blank($from) && blank($until)) {
                            return;
                        }

                        $column = $query->getModel()->qualifyColumn('document_date');

                        if (filled($from)) {
                            $query->whereDate($column, '>=', $from);
                        }

                        if (filled($until)) {
                            $query->whereDate($column, '<=', $until);
                        }
                    }),
                Tables\Filters\SelectFilter::make('signature')
                    ->label('Signature')
                    ->options([
                        'signed' => 'Signed',
                        'unsigned' => 'Unsigned',
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if (! is_string($value) || $value === '') {
                            return;
                        }

                        $signedIds = [];
                        $unsignedIds = [];
                        $documents = Document::query()
                            ->with(['documentSigning', 'contractSigning'])
                            ->whereIn('id', array_column($this->rows(), 'document_id') ?: [0])
                            ->get();

                        foreach ($documents as $document) {
                            $mark = $document->signatureMark();
                            $isSigned = $mark === DocumentSignatureMark::Physical
                                || $mark === DocumentSignatureMark::Electronic;

                            if ($isSigned) {
                                $signedIds[] = (int) $document->getKey();
                            } else {
                                $unsignedIds[] = (int) $document->getKey();
                            }
                        }

                        $ids = $value === 'signed' ? $signedIds : $unsignedIds;
                        $query->whereIn('id', $ids !== [] ? $ids : [0]);
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(['default' => 4])
            ->recordUrl(null)
            ->recordAction(null)
            ->recordActions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Approve document')
                    ->modalDescription(fn (Document $record): string => $record->currentUserHasPendingApproval()
                        || $record->hasDocumentApprovers()
                        ? 'Confirm your approval for "'.$record->name.'"? Other pending approvals or signatures may still be required.'
                        : 'Approve and lock "'.$record->name.'"?')
                    ->modalSubmitActionLabel('Approve')
                    ->visible(fn (Document $record): bool => $record->currentUserCanApprove())
                    ->action(function (Document $record): void {
                        $previous = $record->registryStatus();

                        if ($record->paymentReport !== null) {
                            DocumentResource::confirmPaymentReportDocument($record);
                        } elseif ($record->dividendPaymentReport !== null) {
                            DocumentResource::confirmDividendPaymentReportDocument($record);
                        } elseif ($record->currentUserHasPendingApproval() || $record->hasDocumentApprovers()) {
                            DocumentResource::confirmOrJoinDocumentApproval($record);
                        } else {
                            DocumentResource::approveDocument($record);
                        }

                        $record->refresh();

                        if (DocumentResource::shouldAskApprovingPersons($previous, $record)) {
                            $this->openApprovingPersonsPopup($record);
                        }
                    }),
                Action::make('sign')
                    ->label('Sign')
                    ->icon('heroicon-o-finger-print')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading('Sign document')
                    ->modalDescription(fn (Document $record): string => $record->awaitsDokobitSignature()
                        ? 'Open Dokobit to complete your digital signature for "'.$record->name.'".'
                        : 'Start Dokobit digital signing for "'.$record->name.'"? You will be the signer.')
                    ->modalSubmitActionLabel('Sign')
                    ->visible(fn (Document $record): bool => $record->currentUserCanSign())
                    ->action(fn (Document $record) => DocumentResource::signDocument($record, $this)),
                Action::make('requestApproval')
                    ->label('Request approval')
                    ->icon('heroicon-o-user-plus')
                    ->modalHeading('Request approval')
                    ->modalDescription(fn (Document $record): string => 'Ask colleagues to approve "'.$record->name.'" inside this system.')
                    ->modalSubmitActionLabel('Send request')
                    ->visible(fn (Document $record): bool => $this->canRequestWorkflow($record))
                    ->form(fn (): array => [
                        DocumentApprovalForm::approverFieldset($this->staffOptions()),
                    ])
                    ->action(function (Document $record, array $data): void {
                        $this->startWorkflow($record, $data[DocumentApprovalForm::APPROVER_IDS] ?? [], [], []);
                    }),
                Action::make('requestSignature')
                    ->label('Request signature')
                    ->icon('heroicon-o-pencil-square')
                    ->modalHeading('Request signature')
                    ->modalDescription(fn (Document $record): string => 'Ask people to sign "'.$record->name.'" on Dokobit.')
                    ->modalSubmitActionLabel('Send request')
                    ->visible(fn (Document $record): bool => $this->canRequestSignature($record))
                    ->form(fn (): array => [
                        DocumentApprovalForm::signerFieldset($this->staffOptions()),
                    ])
                    ->action(function (Document $record, array $data): void {
                        $this->startWorkflow(
                            $record,
                            [],
                            $data[DocumentApprovalForm::SIGNER_IDS] ?? [],
                            $data[DocumentApprovalForm::EXTERNAL_INVITEES] ?? [],
                        );
                    }),
                Action::make('send')
                    ->label('Send')
                    ->icon('heroicon-o-paper-airplane')
                    ->modalHeading(fn (Document $record): string => 'Send '.$record->name)
                    ->modalDescription('The file is attached. The address, text, and result are stored in the email log and the activity log.')
                    ->modalSubmitActionLabel('Send')
                    ->visible(fn (Document $record): bool => $record->hasStoredFile())
                    ->fillForm(fn (Document $record): array => [
                        'email' => $this->defaultRecipientEmail(),
                        'body' => EmployeeDocumentMailer::defaultBody($record, $this->employee()),
                    ])
                    ->form([
                        TextInput::make('email')
                            ->label('Email')
                            ->email()
                            ->required()
                            ->maxLength(255),
                        Textarea::make('body')
                            ->label('Text')
                            ->required()
                            ->rows(8)
                            ->columnSpanFull(),
                    ])
                    ->action(function (Document $record, array $data): void {
                        try {
                            EmployeeDocumentMailer::send(
                                $record,
                                (string) ($data['email'] ?? ''),
                                (string) ($data['body'] ?? ''),
                                auth()->user() instanceof User ? auth()->user() : null,
                            );
                        } catch (\Throwable $exception) {
                            Notification::make()
                                ->title('Email was not sent')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('Document sent')
                            ->body('Sent to '.($data['email'] ?? ''))
                            ->success()
                            ->send();
                    }),
                Action::make('open')
                    ->label('Open')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Document $record): ?string => $record->displayFileUrl())
                    ->openUrlInNewTab()
                    ->visible(fn (Document $record): bool => filled($record->displayFileUrl())),
                Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (Document $record): string => DocumentResource::getUrl('edit', ['record' => $record])),
            ])
            ->defaultSort('document_date', 'desc')
            ->emptyStateHeading('No documents found for this employee');
    }

    private function canRequestWorkflow(Document $record): bool
    {
        return $record->canManageApprovalOrSigningWorkflow()
            && ! $record->isApproved()
            && ! $record->hasCompletedSignature();
    }

    private function canRequestSignature(Document $record): bool
    {
        return $this->canRequestWorkflow($record)
            && ! $record->awaitsDokobitSignature()
            && $record->hasStoredFile();
    }

    /**
     * @param  list<int|string>  $approverIds
     * @param  list<int|string>  $signerIds
     * @param  list<array{name?: string, surname?: string, email?: string}>  $externalInvitees
     */
    private function startWorkflow(Document $record, array $approverIds, array $signerIds, array $externalInvitees): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        try {
            $result = DocumentWorkflow::start($record, $user, $approverIds, $signerIds, $externalInvitees);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Could not send the request')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $signing = $result['signing'];
        Notification::make()
            ->title($signing !== null ? 'Signature requested' : 'Approval requested')
            ->success()
            ->send();

        if (
            $signing !== null
            && $result['document']->awaitsDokobitSignature()
            && $signing->signerForUser($user)
        ) {
            DokobitSigningUi::openForDocument($this, $result['document'], $user);
        }
    }

    /**
     * @return array<int, string>
     */
    private function staffOptions(): array
    {
        $select = DocumentDokobitSigner::signerSelectOptions(
            auth()->user() instanceof User ? auth()->user() : null,
        );

        return $select['options'];
    }

    private function defaultRecipientEmail(): string
    {
        $employee = $this->employee();
        $company = trim((string) $employee->company_email);
        if ($company !== '') {
            return $company;
        }

        return trim((string) $employee->email);
    }

    private function employee(): Employee
    {
        $record = $this->getRecord();
        if (! $record instanceof Employee) {
            throw new \RuntimeException('Documents page requires an employee.');
        }

        return $record;
    }

    private function documentsQuery(): Builder
    {
        $ids = array_column($this->rows(), 'document_id');

        return Document::query()
            ->with([
                'documentSigning.signers',
                'contractSigning.signers',
                'approvers',
                'paymentReport',
                'dividendPaymentReport',
            ])
            ->when(
                $ids === [],
                fn (Builder $query): Builder => $query->whereRaw('0 = 1'),
                fn (Builder $query): Builder => $query->whereIn('id', $ids),
            );
    }

    private function typeLabelFor(Document $document): string
    {
        foreach ($this->rows() as $row) {
            if ($row['document_id'] === (int) $document->getKey()) {
                return $row['type_label'];
            }
        }

        return 'Document';
    }

    /**
     * @return array<string, string>
     */
    private function typeOptions(): array
    {
        $options = [];

        foreach ($this->rows() as $row) {
            $options[$row['type_label']] = $row['type_label'];
        }

        asort($options);

        return $options;
    }

    /**
     * @return list<array{document_id: int, type_label: string, date: string, name: string, url: ?string}>
     */
    private function rows(): array
    {
        return EmployeeDocumentsList::rowsFor($this->employee());
    }
}
