<?php

namespace App\Filament\Admin\Pages;

use App\Enums\DocumentStatus;
use App\Filament\Admin\Concerns\HasDokobitSigningModal;
use App\Filament\Admin\Concerns\SelectsApprovingPersonsAfterStatus;
use App\Filament\Admin\Concerns\ShowsRelatedDocuments;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Resources\Documents\DocumentSignAction;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Notifications\Notification;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class IncompleteDocuments extends Page implements HasTable
{
    use HasDokobitSigningModal;
    use InteractsWithTable;
    use SelectsApprovingPersonsAfterStatus;
    use ShowsRelatedDocuments;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?string $navigationLabel = 'Incomplete documents';

    protected static string|UnitEnum|null $navigationGroup = 'Documents';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Incomplete documents';

    protected static ?string $slug = 'incomplete-documents';

    protected string $view = 'filament.admin.pages.incomplete-documents';

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Document::query()->incomplete()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Document::query()
                    ->incomplete()
                    ->with([
                        'documentType',
                        'uploadedBy',
                        'approvedBy',
                        'approvers',
                        'paymentReport.pendingApprovers',
                        'dividendPaymentReport.pendingApprovers',
                        'contractSigning.signers',
                        'documentSigning.signers',
                        'relatedDocuments.documentType',
                        'documentsLinkingHere.documentType',
                    ])
            )
            ->columns([
                Tables\Columns\TextColumn::make('document_date')
                    ->label('Date')
                    ->date('Y-m-d')
                    ->sortable(),

                Tables\Columns\TextColumn::make('name')
                    ->label('Document name')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\ViewColumn::make('related_documents_count')
                    ->label('Related')
                    ->view('filament.admin.tables.columns.document-related-count')
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('documentType.name')
                    ->label('Document type')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\SelectColumn::make('registry_status')
                    ->label('Registry status')
                    ->options(DocumentStatus::options())
                    ->selectablePlaceholder(false)
                    ->getStateUsing(fn (Document $record): string => $record->registryStatus()->value)
                    ->updateStateUsing(function (Document $record, mixed $state, mixed $livewire): string {
                        $status = DocumentStatus::tryFrom((string) $state) ?? DocumentStatus::New;
                        $previous = $record->registryStatus();

                        try {
                            DocumentResource::changeRegistryStatus($record, $status);
                        } catch (\Throwable $exception) {
                            Notification::make()
                                ->title('Could not change status')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            return $record->fresh()?->registryStatus()->value
                                ?? $record->registryStatus()->value;
                        }

                        $fresh = $record->fresh() ?? $record;

                        if (DocumentResource::shouldAskApprovingPersons($previous, $fresh) && is_object($livewire) && method_exists($livewire, 'openApprovingPersonsPopup')) {
                            $livewire->openApprovingPersonsPopup($fresh);
                        }

                        return $fresh->registryStatus()->value;
                    }),

                Tables\Columns\TextColumn::make('status')
                    ->label('Workflow')
                    ->badge()
                    ->color(fn (Document $record): string => $record->pendingApproverLabels() !== [] ? 'warning' : 'gray')
                    ->getStateUsing(fn (Document $record): string => $record->statusLabel())
                    ->tooltip(function (Document $record): ?string {
                        $summary = $record->missingApprovalSummary();
                        if ($summary === '—' || $summary === '') {
                            return null;
                        }

                        $pending = $record->pendingApproverLabels();

                        return $pending !== []
                            ? 'Missing approval from: '.implode(', ', $pending)
                            : 'Awaiting: '.$summary;
                    }),

                Tables\Columns\TextColumn::make('missing_approval')
                    ->label('Awaiting approval from')
                    ->getStateUsing(fn (Document $record): string => $record->missingApprovalSummary())
                    ->description(function (Document $record): ?string {
                        if ($record->paymentReport?->status) {
                            return $record->paymentReport->status->label();
                        }

                        if ($record->dividendPaymentReport?->status) {
                            return $record->dividendPaymentReport->status->label();
                        }

                        if ($record->contractSigning?->status) {
                            return $record->contractSigning->status->label();
                        }

                        if ($record->documentSigning?->status) {
                            return $record->documentSigning->status->label();
                        }

                        return null;
                    })
                    ->tooltip(fn (Document $record): ?string => ($labels = $record->pendingApproverLabels()) !== []
                        ? 'Missing approval from: '.implode(', ', $labels)
                        : null)
                    ->badge(fn (Document $record): bool => $record->pendingApproverLabels() !== [])
                    ->color('warning')
                    ->wrap(),

                Tables\Columns\TextColumn::make('uploadedBy.name')
                    ->label('Uploaded by')
                    ->formatStateUsing(fn (Document $record): string => $record->uploadedBy?->fullName() ?: '—')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('file_path')
                    ->label('File')
                    ->formatStateUsing(function (Document $record): string {
                        if (filled($record->sharepoint_path)) {
                            return basename(str_replace('\\', '/', (string) $record->sharepoint_path));
                        }

                        return filled($record->file_path)
                            ? basename((string) $record->file_path)
                            : '—';
                    })
                    ->url(fn (Document $record): ?string => $record->displayFileUrl())
                    ->openUrlInNewTab()
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('document_type_id')
                    ->label('Document type')
                    ->options(fn (): array => DocumentType::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->preload()
                    ->native(false),

                SelectFilter::make('workflow_status')
                    ->label('Status')
                    ->options([
                        'pending_approval' => 'Awaiting confirmation',
                        'pending_signing' => 'Awaiting signatures',
                        'pending_both' => 'Awaiting approvals & signatures',
                        'manual' => 'Awaiting approval / signature',
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if (! filled($value)) {
                            return;
                        }

                        /** @var Builder<Document> $documents */
                        $documents = $query;

                        match ((string) $value) {
                            'pending_approval' => $documents->pendingApproval()->notPendingSigning(),
                            'pending_signing' => $documents->pendingSigning()->notPendingApproval(),
                            'pending_both' => $documents->pendingApproval()->pendingSigning(),
                            'manual' => $documents->notPendingApproval()->notPendingSigning(),
                            default => null,
                        };
                    }),

                SelectFilter::make('user_uploaded_id')
                    ->label('Author')
                    ->options(function (): array {
                        $ids = Document::query()
                            ->incomplete()
                            ->whereNotNull('user_uploaded_id')
                            ->distinct()
                            ->pluck('user_uploaded_id');

                        if ($ids->isEmpty()) {
                            return [];
                        }

                        return User::query()
                            ->whereIn('id', $ids)
                            ->orderBy('surname')
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (User $user): array => [
                                $user->getKey() => $user->fullName() !== ''
                                    ? $user->fullName()
                                    : (string) ($user->email ?? 'User #'.$user->getKey()),
                            ])
                            ->all();
                    })
                    ->searchable()
                    ->preload()
                    ->native(false),

                Filter::make('document_date')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('on')
                            ->label('Exact date')
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        if (! filled($data['on'] ?? null)) {
                            return;
                        }

                        $query->whereDate('document_date', $data['on']);
                    })
                    ->indicateUsing(function (array $data): array {
                        if (! filled($data['on'] ?? null)) {
                            return [];
                        }

                        return ['Date: '.$data['on']];
                    }),

                Filter::make('document_date_range')
                    ->label('Date range')
                    ->schema([
                        DatePicker::make('from')
                            ->label('From')
                            ->native(false),
                        DatePicker::make('until')
                            ->label('Until')
                            ->native(false),
                    ])
                    ->columns(2)
                    ->query(function (Builder $query, array $data): void {
                        if (filled($data['from'] ?? null)) {
                            $query->whereDate('document_date', '>=', $data['from']);
                        }

                        if (filled($data['until'] ?? null)) {
                            $query->whereDate('document_date', '<=', $data['until']);
                        }
                    })
                    ->indicateUsing(function (array $data): array {
                        $bits = [];
                        if (filled($data['from'] ?? null)) {
                            $bits[] = 'from '.$data['from'];
                        }
                        if (filled($data['until'] ?? null)) {
                            $bits[] = 'until '.$data['until'];
                        }

                        return $bits === [] ? [] : ['Date range: '.implode(' ', $bits)];
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(3)
            ->deferFilters(false)
            ->defaultSort('document_date', 'desc')
            ->emptyStateHeading('No incomplete documents')
            ->emptyStateDescription('Documents waiting for approval or signature will appear here.')
            ->recordActions([
                Action::make('openSharepoint')
                    ->label('SharePoint')
                    ->icon('heroicon-o-document-text')
                    ->iconButton()
                    ->color('info')
                    ->tooltip('Open PDF')
                    ->url(fn (Document $record): ?string => $record->sharepoint_web_url)
                    ->openUrlInNewTab()
                    ->visible(fn (Document $record): bool => $record->hasSharepointLink()),

                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Approve document')
                    ->modalDescription(fn (Document $record): string => $record->currentUserHasPendingApproval()
                        || $record->hasDocumentApprovers()
                        ? 'Confirm your approval for "'.$record->name.'"? Other pending approvals/signatures may still be required.'
                        : 'Approve and lock "'.$record->name.'"?')
                    ->modalSubmitActionLabel('Approve')
                    ->visible(fn (Document $record): bool => $record->currentUserCanApprove())
                    ->action(function (Document $record): void {
                        $ok = false;
                        $previous = $record->registryStatus();

                        if ($record->paymentReport !== null) {
                            $ok = DocumentResource::confirmPaymentReportDocument($record);
                        } elseif ($record->dividendPaymentReport !== null) {
                            $ok = DocumentResource::confirmDividendPaymentReportDocument($record);
                        } elseif ($record->currentUserHasPendingApproval() || $record->hasDocumentApprovers()) {
                            $ok = DocumentResource::confirmOrJoinDocumentApproval($record);
                        } else {
                            $ok = DocumentResource::approveDocument($record);
                        }

                        $record->refresh();

                        if ($ok) {
                            $this->resetTable();
                        }

                        if ($ok && DocumentResource::shouldAskApprovingPersons($previous, $record)) {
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
                    ->action(function (Document $record) {
                        return DocumentResource::signDocument($record, $this);
                    }),

                DocumentSignAction::make(),

                EditAction::make()
                    ->url(fn (Document $record): string => DocumentResource::getUrl('edit', ['record' => $record])),
            ]);
    }
}
