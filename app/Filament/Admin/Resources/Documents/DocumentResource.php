<?php

namespace App\Filament\Admin\Resources\Documents;

use App\Enums\DocumentConfirmationAudience;
use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentStatus;
use App\Filament\Admin\Concerns\CreatesBrandedDocumentPdf;
use App\Filament\Admin\Support\DokobitSigningUi;
use App\Filament\Admin\Tables\Columns\ApprovingPersonsColumn;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Services\DividendPaymentReportApprover;
use App\Services\DocumentApprover;
use App\Services\DocumentDokobitSigner;
use App\Services\DocumentStatusService;
use App\Services\DocumentWorkflow;
use App\Services\EmployeeContractSigner;
use App\Services\EmployeePaymentReportApprover;
use App\Services\SharepointDocumentUploader;
use App\Support\UploadLimits;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use UnitEnum;

class DocumentResource extends Resource
{
    protected static ?string $model = Document::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-folder';

    protected static ?string $navigationLabel = 'Documents';

    protected static ?string $modelLabel = 'Document';

    protected static ?string $pluralModelLabel = 'Documents';

    protected static string|UnitEnum|null $navigationGroup = 'Documents';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('document_date')
                    ->label('Document date')
                    ->required(fn (): bool => self::userCanEditDocumentDates())
                    ->default(fn (): string => now()->toDateString())
                    ->native(false)
                    ->displayFormat('Y-m-d')
                    ->live()
                    ->helperText('Only an administrator can change this date.')
                    ->disabled(fn (): bool => ! self::userCanEditDocumentDates())
                    ->dehydrated(fn (): bool => self::userCanEditDocumentDates()),

                DatePicker::make('uploaded_on')
                    ->label('Uploaded on')
                    ->required(fn (): bool => self::userCanEditDocumentDates())
                    ->default(fn (): string => now()->toDateString())
                    ->native(false)
                    ->displayFormat('Y-m-d')
                    ->helperText('When the file was uploaded. Can differ from the document date. Only an administrator can change it.')
                    ->disabled(fn (): bool => ! self::userCanEditDocumentDates())
                    ->dehydrated(fn (): bool => self::userCanEditDocumentDates()),

                Forms\Components\Select::make('signature_mark')
                    ->label('Signature')
                    ->options([
                        DocumentSignatureMark::Unsigned->value => DocumentSignatureMark::Unsigned->label(),
                        DocumentSignatureMark::Physical->value => DocumentSignatureMark::Physical->label(),
                        DocumentSignatureMark::Electronic->value => DocumentSignatureMark::Electronic->label(),
                    ])
                    ->native(false)
                    ->placeholder('Awaiting e-signature')
                    ->helperText('Unsigned, signed on paper, or signed electronically.')
                    ->disabled(fn (?Document $record): bool => ($record?->isLocked() ?? false) && ! self::userCanEditDocumentDates()),

                Forms\Components\Select::make('status')
                    ->label('Status')
                    ->options(DocumentStatus::options())
                    ->default(DocumentStatus::New->value)
                    ->required()
                    ->native(false)
                    ->helperText('New, approved in or outside the system, signed, paper signed, no approval needed, or cancelled.')
                    ->disabled(fn (?Document $record): bool => ($record?->isLocked() ?? false) && ! self::userCanEditDocumentDates()),

                Forms\Components\DateTimePicker::make('status_changed_at')
                    ->label('Status date')
                    ->native(false)
                    ->seconds(false)
                    ->displayFormat('Y-m-d H:i')
                    ->helperText('Date of the latest status change.')
                    ->disabled(fn (?Document $record): bool => ($record?->isLocked() ?? false) && ! self::userCanEditDocumentDates()),

                Forms\Components\Select::make('approving_person_ids')
                    ->label('Approving persons')
                    ->options(fn (?Document $record): array => self::approvingPersonOptions($record))
                    ->getOptionLabelsUsing(fn (array $values): array => self::approvingPersonLabels($values))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->helperText('People who approved or signed. Leave blank to use the workflow names.')
                    ->disabled(fn (?Document $record): bool => $record?->approvingPersonsAreLocked() ?? false),

                DatePicker::make('valid_to')
                    ->label('Valid to')
                    ->native(false)
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\TextInput::make('name')
                    ->label('Document name')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('document_type_id')
                    ->label('Document type')
                    ->relationship('documentType', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false)
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('project_id')
                    ->label('Project')
                    ->relationship(
                        name: 'project',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->where('archived', false),
                    )
                    ->getOptionLabelFromRecordUsing(fn (Project $record): string => $record->label())
                    ->searchable(['name', 'code'])
                    ->preload()
                    ->native(false)
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('relatedDocuments')
                    ->label('Related documents')
                    ->relationship(
                        name: 'relatedDocuments',
                        titleAttribute: 'name',
                        modifyQueryUsing: function (Builder $query, ?Document $record): Builder {
                            $query->with('documentType')->orderByDesc('document_date')->orderBy('name');

                            if ($record?->getKey() !== null) {
                                $query->whereKeyNot($record->getKey());
                            }

                            return $query;
                        },
                    )
                    ->getOptionLabelFromRecordUsing(fn (Document $document): string => $document->relatedDocumentsLabel())
                    ->multiple()
                    ->searchable()
                    ->getSearchResultsUsing(function (string $search, Component $livewire): array {
                        $term = trim($search);
                        if (mb_strlen($term) < 1) {
                            return [];
                        }

                        $record = method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;
                        $excludeId = $record instanceof Document ? $record->getKey() : null;

                        return Document::query()
                            ->with('documentType')
                            ->when(
                                filled($excludeId),
                                fn (Builder $query): Builder => $query->whereKeyNot($excludeId),
                            )
                            ->where(function (Builder $query) use ($term): void {
                                $like = '%'.$term.'%';
                                $query
                                    ->where('name', 'like', $like)
                                    ->orWhereHas(
                                        'documentType',
                                        fn (Builder $types): Builder => $types->where('name', 'like', $like),
                                    );
                            })
                            ->orderByDesc('document_date')
                            ->orderBy('name')
                            ->limit(50)
                            ->get()
                            ->mapWithKeys(fn (Document $document): array => [
                                (string) $document->getKey() => $document->relatedDocumentsLabel(),
                            ])
                            ->all();
                    })
                    ->getOptionLabelsUsing(function (array $values): array {
                        return Document::query()
                            ->with('documentType')
                            ->whereIn('id', $values)
                            ->get()
                            ->mapWithKeys(fn (Document $document): array => [
                                (string) $document->getKey() => $document->relatedDocumentsLabel(),
                            ])
                            ->all();
                    })
                    ->preload(false)
                    ->native(false)
                    ->helperText('Search existing documents by name or type.')
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('watchers')
                    ->label('Extra expiration watchers')
                    ->relationship('watchers', 'name')
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => filled(trim($record->fullName())) !== ''
                        ? $record->fullName()
                        : (string) ($record->email ?? ''))
                    ->multiple()
                    ->searchable(['name', 'surname', 'email'])
                    ->preload()
                    ->native(false)
                    ->helperText('People who confirmed this document are notified automatically (1 month, 2 weeks, expired). Add extra watchers here if needed.')
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('customers')
                    ->label('Assigned customers')
                    ->relationship(
                        name: 'customers',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query->role(User::ROLE_CUSTOMER),
                    )
                    ->getOptionLabelFromRecordUsing(function (User $record): string {
                        $person = trim(implode(' ', array_filter([$record->name, $record->surname])));

                        if (filled($record->company_name)) {
                            return $person !== ''
                                ? "{$record->company_name} ({$person})"
                                : $record->company_name;
                        }

                        return $person !== '' ? $person : (string) ($record->email ?? $record->name ?? '');
                    })
                    ->multiple()
                    ->searchable(['name', 'surname', 'email', 'company_name'])
                    ->preload()
                    ->native(false)
                    ->helperText('These customers see this document in self-service → Documents.')
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('confirmation_audience')
                    ->label('Confirmation audience')
                    ->options(DocumentConfirmationAudience::options())
                    ->default(DocumentConfirmationAudience::None->value)
                    ->required()
                    ->native(false)
                    ->live()
                    ->helperText('Who must periodically confirm they have read this document (when the type has revalidation months).')
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('confirmationUsers')
                    ->label('Specific confirmation users')
                    ->relationship('confirmationUsers', 'name')
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => filled(trim($record->fullName())) !== ''
                        ? $record->fullName()
                        : (string) ($record->email ?? ''))
                    ->multiple()
                    ->searchable(['name', 'surname', 'email'])
                    ->preload()
                    ->native(false)
                    ->visible(fn (Get $get): bool => $get('confirmation_audience') === DocumentConfirmationAudience::SpecificUsers->value)
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Placeholder::make('owner')
                    ->label('Owner')
                    ->content(fn (?Document $record): string => $record?->uploadedBy?->fullName()
                        ?: ($record?->uploadedBy?->email ?: '—'))
                    ->visible(fn (?Document $record): bool => $record !== null),

                Forms\Components\Placeholder::make('existing_files')
                    ->label('Attached files')
                    ->content(function (?Document $record): HtmlString {
                        if ($record === null) {
                            return new HtmlString('');
                        }

                        $status = match (true) {
                            $record->isApproved() => '<p class="mb-2 text-sm font-medium text-success-600 dark:text-success-400">Approved — files are locked.</p>',
                            $record->hasCompletedSignature() => '<p class="mb-2 text-sm font-medium text-success-600 dark:text-success-400">Signed — files are locked.</p>',
                            $record->awaitsDokobitSignature() => '<p class="mb-2 text-sm font-medium text-warning-600 dark:text-warning-400">Signature in progress — files are locked.</p>',
                            default => '',
                        };

                        if (! is_array($record->sharepoint_files) || $record->sharepoint_files === []) {
                            return new HtmlString(
                                $status.'<span class="text-sm text-gray-500">No files attached yet.</span>'
                            );
                        }

                        $items = [];
                        foreach ($record->sharepoint_files as $file) {
                            if (! is_array($file)) {
                                continue;
                            }
                            $name = e((string) ($file['name'] ?? basename((string) ($file['path'] ?? 'file'))));
                            $url = filled($file['web_url'] ?? null) ? e((string) $file['web_url']) : null;
                            $items[] = $url
                                ? '<li><a href="'.$url.'" target="_blank" rel="noopener" class="text-primary-600 hover:underline dark:text-primary-400">'.$name.'</a></li>'
                                : '<li>'.$name.'</li>';
                        }

                        return new HtmlString(
                            $status.'<ul class="list-disc space-y-1 ps-5 text-sm text-gray-700 dark:text-gray-200">'.implode('', $items).'</ul>'
                        );
                    })
                    ->visible(fn (?Document $record): bool => $record !== null)
                    ->columnSpanFull(),

                Forms\Components\FileUpload::make('file_path')
                    ->label(fn (?Document $record): string => ($record?->attachedFilesCount() ?? 0) > 0
                        ? 'Add more files'
                        : 'File')
                    ->disk('public')
                    ->directory('documents/tmp')
                    ->visibility('public')
                    ->multiple()
                    ->reorderable()
                    ->acceptedFileTypes([
                        'application/pdf',
                        'application/vnd.ms-excel',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/msword',
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    ])
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->downloadable(false)
                    ->openable(false)
                    ->live()
                    ->helperText(function (?Document $record): string {
                        return UploadLimits::withExistingNote(
                            match (true) {
                                $record === null => 'Optional on save. Required to approve or sign. Files are stored on SharePoint only (temporary local upload is removed after save).',
                                $record->hasStoredFile() => 'Upload additional file(s). Existing SharePoint files are kept. A file is required to approve or sign.',
                                default => 'Optional on save. Required to approve or sign. Files are stored on SharePoint only (temporary local upload is removed after save).',
                            },
                        );
                    })
                    ->visible(fn (?Document $record): bool => $record === null || $record->canAttachFiles())
                    ->dehydrated(fn (?Document $record): bool => $record === null || $record->canAttachFiles())
                    ->rules([
                        fn (Get $get, ?Document $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                            DocumentApprovalForm::validateWorkflowSelection($get, $record, $fail);
                        },
                    ])
                    ->columnSpanFull(),

                Forms\Components\RichEditor::make('document_body')
                    ->label('Text')
                    ->helperText('Type the document here, or upload a file above. The preview below updates when you leave this field. On save, the text is stored as a branded PDF.')
                    ->fileAttachments(false)
                    ->live(onBlur: true)
                    ->toolbarButtons([
                        ['bold', 'italic', 'underline'],
                        ['h2', 'h3'],
                        ['alignStart', 'alignCenter', 'alignEnd'],
                        ['bulletList', 'orderedList'],
                        ['undo', 'redo'],
                    ])
                    ->extraInputAttributes([
                        'class' => 'ss-create-pdf-editor',
                        'style' => 'min-height: 16rem;',
                    ])
                    ->dehydrated(false)
                    ->visible(fn (?Document $record): bool => $record === null || $record->canAttachFiles())
                    ->disabled(fn (?Document $record): bool => $record?->isLocked() ?? false)
                    ->columnSpanFull(),

                Forms\Components\ViewField::make('document_body_preview')
                    ->label('Preview')
                    ->view('filament.admin.components.generated-pdf-preview')
                    ->viewData(fn (Get $get): array => [
                        'url' => CreatesBrandedDocumentPdf::previewUrl(
                            (string) ($get('name') ?? ''),
                            $get('document_date'),
                            $get('document_body'),
                        ),
                    ])
                    ->visible(function (Get $get, ?Document $record): bool {
                        if ($record !== null && ! $record->canAttachFiles()) {
                            return false;
                        }

                        return trim(strip_tags(CreatesBrandedDocumentPdf::editorHtml($get('document_body')))) !== '';
                    })
                    ->dehydrated(false)
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('filename')
                    ->label('Filename')
                    ->content(fn (Get $get, ?Document $record): string => static::filenamePreviewFromForm($get, $record))
                    ->columnSpanFull(),

                ...DocumentApprovalForm::formComponents(),

                DocumentApprovalForm::statusPanel(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('uploaded_on')
                    ->label('Uploaded')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('document_date')
                    ->label('Date')
                    ->date('Y-m-d')
                    ->sortable(),

                Tables\Columns\TextColumn::make('name')
                    ->label('Document name')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->extraCellAttributes([
                        'class' => 'max-w-[18rem] break-words',
                    ])
                    ->description(fn (Document $record): ?string => $record->trashed() ? 'Deleted' : null)
                    ->color(fn (Document $record): ?string => $record->trashed() ? 'danger' : null)
                    ->url(fn (Document $record): ?string => $record->displayFileUrl())
                    ->openUrlInNewTab()
                    ->placeholder('—'),

                Tables\Columns\ViewColumn::make('related_documents_count')
                    ->label('Related')
                    ->view('filament.admin.tables.columns.document-related-count')
                    ->alignCenter()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('documentType.name')
                    ->label('Document type')
                    ->sortable()
                    ->searchable()
                    ->wrap(),

                Tables\Columns\SelectColumn::make('status')
                    ->label('Status')
                    ->options(DocumentStatus::options())
                    ->selectablePlaceholder(false)
                    ->native(false)
                    ->sortable()
                    ->getStateUsing(fn (Document $record): string => $record->registryStatus()->value)
                    ->disabled(fn (Document $record): bool => $record->trashed()
                        || ($record->isLocked() && ! self::userCanEditDocumentDates()))
                    ->extraAttributes(['class' => 'min-w-[11rem]'])
                    ->updateStateUsing(function (Document $record, mixed $state, mixed $livewire): string {
                        $status = DocumentStatus::tryFrom((string) $state) ?? DocumentStatus::New;
                        $previous = $record->registryStatus();

                        try {
                            static::changeRegistryStatus($record, $status);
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

                        if (static::shouldAskApprovingPersons($previous, $fresh) && is_object($livewire) && method_exists($livewire, 'openApprovingPersonsPopup')) {
                            $livewire->openApprovingPersonsPopup($fresh);
                        }

                        return $fresh->registryStatus()->value;
                    }),

                Tables\Columns\TextColumn::make('status_changed_at')
                    ->label('Status date')
                    ->date('Y-m-d')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),

                ApprovingPersonsColumn::make('approving_person_ids')
                    ->label('Approving persons')
                    ->getStateUsing(fn (Document $record): array => $record->resolvedApprovingPersonIds())
                    ->disabled(fn (Document $record): bool => $record->trashed()
                        || $record->approvingPersonsAreLocked())
                    ->rules(['nullable', 'array'])
                    ->updateStateUsing(function (Document $record, mixed $state): array {
                        if (! $record->approvingPersonsAreLocked()) {
                            $record->syncApprovingPersons(is_array($state) ? $state : []);
                        }

                        return $record->fresh()?->resolvedApprovingPersonIds() ?? [];
                    })
                    ->toggleable(),

                Tables\Columns\TextColumn::make('project.name')
                    ->label('Project')
                    ->formatStateUsing(fn (Document $record): string => $record->project?->label() ?: '—')
                    ->sortable()
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('project', function (Builder $projects) use ($search): void {
                            $projects->where(function (Builder $match) use ($search): void {
                                $match->where('name', 'like', "%{$search}%")
                                    ->orWhere('code', 'like', "%{$search}%");
                            });
                        });
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('uploadedBy.name')
                    ->label('Owner')
                    ->formatStateUsing(fn (Document $record): string => $record->uploadedBy?->fullName()
                        ?: ($record->uploadedBy?->email ?: '—'))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('uploadedBy', function (Builder $users) use ($search): void {
                            $users->where(function (Builder $match) use ($search): void {
                                $match->where('name', 'like', "%{$search}%")
                                    ->orWhere('surname', 'like', "%{$search}%")
                                    ->orWhere('email', 'like', "%{$search}%");
                            });
                        });
                    })
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\ViewColumn::make('attached_files_display')
                    ->label('Files')
                    ->view('filament.admin.tables.columns.document-files-count')
                    ->alignCenter()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderByRaw(
                            '(CASE
                                WHEN sharepoint_files IS NOT NULL AND JSON_LENGTH(sharepoint_files) > 0 THEN JSON_LENGTH(sharepoint_files)
                                WHEN sharepoint_item_id IS NOT NULL AND sharepoint_item_id != \'\' THEN 1
                                WHEN file_path IS NOT NULL AND file_path != \'\' THEN 1
                                ELSE 0
                            END) '.$direction
                        );
                    }),

                Tables\Columns\TextColumn::make('approver_full_name')
                    ->label('Approved')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->getStateUsing(function (Document $record): string {
                        $labels = $record->approvalColumnLabels();

                        return $labels !== [] ? implode(', ', $labels) : '—';
                    })
                    ->description(fn (Document $record): ?string => $record->isApproved()
                        ? optional($record->approval_date)?->format('Y-m-d')
                        : ($record->pendingInternalApproverLabels() !== [] ? 'Pending' : null))
                    ->tooltip(function (Document $record): ?string {
                        $labels = $record->approvalColumnLabels();
                        $parts = $labels !== [] ? [implode(', ', $labels)] : [];

                        $approvalDate = $record->approval_date;
                        if ($record->isApproved() && $approvalDate instanceof CarbonInterface) {
                            $parts[] = $approvalDate->format('Y-m-d H:i:s');
                        } elseif ($record->pendingInternalApproverLabels() !== []) {
                            $parts[] = 'Pending confirmation';
                        }

                        return $parts !== [] ? implode(' · ', $parts) : null;
                    })
                    ->limit(28)
                    ->icon(fn (Document $record): string => $record->isApproved()
                        ? 'heroicon-o-lock-closed'
                        : 'heroicon-o-lock-open')
                    ->color(fn (Document $record): string => $record->isApproved()
                        ? 'success'
                        : ($record->pendingInternalApproverLabels() !== [] ? 'warning' : 'gray')),

                Tables\Columns\TextColumn::make('signed_summary')
                    ->label('Signed')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->getStateUsing(function (Document $record): string {
                        $labels = $record->signedColumnLabels();

                        return $labels !== [] ? implode(', ', $labels) : '—';
                    })
                    ->tooltip(function (Document $record): ?string {
                        $labels = $record->signedColumnLabels();

                        return $labels !== [] ? implode(', ', $labels) : null;
                    })
                    ->limit(28)
                    ->color(fn (Document $record): string => $record->signedColumnLabels() !== []
                        ? (
                            collect($record->signedColumnLabels())->contains(fn (string $label): bool => str_contains($label, '(pending)'))
                                ? 'warning'
                                : 'success'
                        )
                        : 'gray'),
            ])
            ->filters([
                SelectFilter::make('project_id')
                    ->label('Project')
                    ->relationship('project', 'name')
                    ->getOptionLabelFromRecordUsing(fn (Project $record): string => $record->label())
                    ->searchable(['name', 'code'])
                    ->preload()
                    ->native(false),

                Tables\Filters\TernaryFilter::make('flag_approved')
                    ->label('Approved')
                    ->placeholder('All')
                    ->trueLabel('Approved only')
                    ->falseLabel('Not approved'),

                Tables\Filters\TernaryFilter::make('pending_approval')
                    ->label('Pending approval')
                    ->placeholder('All')
                    ->trueLabel('Pending approval')
                    ->falseLabel('Not pending approval')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->pendingApproval(),
                        false: fn (Builder $query): Builder => $query->notPendingApproval(),
                        blank: fn (Builder $query): Builder => $query,
                    ),

                Tables\Filters\TernaryFilter::make('signed')
                    ->label('Signed')
                    ->placeholder('All')
                    ->trueLabel('Signed only')
                    ->falseLabel('Not signed')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->signed(),
                        false: fn (Builder $query): Builder => $query->notSigned(),
                        blank: fn (Builder $query): Builder => $query,
                    ),

                Tables\Filters\TernaryFilter::make('pending_signing')
                    ->label('Pending signing')
                    ->placeholder('All')
                    ->trueLabel('Pending signing')
                    ->falseLabel('Not pending signing')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->pendingSigning(),
                        false: fn (Builder $query): Builder => $query->notPendingSigning(),
                        blank: fn (Builder $query): Builder => $query,
                    ),

                TrashedFilter::make()
                    ->label('Deleted')
                    ->placeholder('Active only')
                    ->trueLabel('Active and deleted')
                    ->falseLabel('Deleted only'),
            ])
            ->defaultSort('document_date', 'desc')
            ->recordActionsColumnLabel('Actions')
            ->recordActionsAlignment('start')
            ->recordActions([
                Action::make('sign')
                    ->label('Sign')
                    ->icon('heroicon-o-finger-print')
                    ->iconButton()
                    ->tooltip('Sign')
                    ->color('info')
                    ->requiresConfirmation()
                    ->modalHeading('Sign document')
                    ->modalDescription(fn (Document $record): string => $record->awaitsDokobitSignature()
                        ? 'Open Dokobit to complete your digital signature for "'.$record->name.'".'
                        : 'Start Dokobit digital signing for "'.$record->name.'"? You will be the signer.')
                    ->modalSubmitActionLabel('Sign')
                    ->visible(fn (Document $record): bool => ! $record->trashed())
                    ->disabled(fn (Document $record): bool => ! $record->currentUserCanSign())
                    ->action(function (Document $record, Component $livewire) {
                        return static::signDocument($record, $livewire);
                    }),

                DocumentSignAction::make()
                    ->iconButton()
                    ->tooltip(fn (Document $record): string => $record->canManageApprovalOrSigningWorkflow()
                        ? 'Approvals & Sign'
                        : 'Open Dokobit')
                    ->visible(fn (Document $record): bool => ! $record->trashed() && auth()->user() instanceof User)
                    ->disabled(fn (Document $record): bool => ! DocumentSignAction::canUse($record)),

                EditAction::make()
                    ->iconButton()
                    ->tooltip('Edit')
                    ->visible(fn (Document $record): bool => ! $record->trashed()),

                DocumentEmailAction::make(),

                DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Delete')
                    ->modalHeading('Delete document')
                    ->modalDescription(fn (Document $record): string => 'Move "'.$record->name.'" to Deleted? The file stays, and the document can be restored.')
                    ->modalSubmitActionLabel('Delete')
                    ->successNotificationTitle('Document moved to Deleted')
                    ->visible(fn (Document $record): bool => ! $record->trashed()),

                ForceDeleteAction::make()
                    ->iconButton()
                    ->tooltip('Delete permanently (incl. SharePoint)')
                    ->modalHeading('Permanently delete document')
                    ->modalDescription(fn (Document $record): string => 'This will permanently delete "'.$record->name.'" and remove its file(s) from SharePoint. This cannot be undone.')
                    ->modalSubmitActionLabel('Delete permanently')
                    ->successNotificationTitle('Document deleted')
                    ->visible(fn (Document $record): bool => $record->trashed() && static::userCanForceDeleteDocuments()),

                RestoreAction::make()
                    ->iconButton()
                    ->tooltip('Restore'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading('Delete selected documents')
                        ->modalDescription('Selected documents will be moved to Deleted. Files stay, and the documents can be restored.')
                        ->modalSubmitActionLabel('Delete')
                        ->successNotificationTitle('Documents moved to Deleted'),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make()
                        ->modalHeading('Permanently delete selected')
                        ->modalDescription('Selected deleted documents and their SharePoint file(s) will be permanently deleted. This cannot be undone.')
                        ->modalSubmitActionLabel('Delete permanently')
                        ->visible(fn (): bool => static::userCanForceDeleteDocuments())
                        ->action(function (iterable $records): void {
                            foreach ($records as $record) {
                                if ($record instanceof Document && $record->trashed()) {
                                    $record->forceDelete();
                                }
                            }
                        }),
                ]),
            ])
            ->checkIfRecordIsSelectableUsing(
                fn (Document $record): bool => ! $record->isLocked() || $record->trashed(),
            );
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'documentType',
            'project',
            'uploadedBy',
            'approvedBy',
            'approvers',
            'paymentReport.pendingApprovers',
            'paymentReport.approvers',
            'dividendPaymentReport.pendingApprovers',
            'dividendPaymentReport.approvers',
            'contractSigning.signers',
            'documentSigning.signers',
            'relatedDocuments.documentType',
            'documentsLinkingHere.documentType',
        ]);
    }

    /**
     * @return array<int, string>
     */
    public static function approvingPersonOptions(?Document $record = null): array
    {
        $options = User::query()
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn (Builder $roles): Builder => $roles->where('name', User::ROLE_CUSTOMER))
            ->orderBy('surname')
            ->orderBy('name')
            ->get(['id', 'name', 'surname', 'email'])
            ->mapWithKeys(fn (User $user): array => [
                (int) $user->getKey() => $user->displayName(),
            ])
            ->all();

        $selectedIds = $record?->resolvedApprovingPersonIds() ?? [];
        $missingIds = array_values(array_filter(
            $selectedIds,
            static fn (int $id): bool => ! array_key_exists($id, $options),
        ));

        if ($missingIds === []) {
            return $options;
        }

        foreach (self::approvingPersonLabels($missingIds) as $id => $label) {
            $options[(int) $id] = $label;
        }

        return $options;
    }

    /**
     * @param  array<int|string>  $values
     * @return array<int, string>
     */
    public static function approvingPersonLabels(array $values): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $values),
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'surname', 'email'])
            ->mapWithKeys(fn (User $user): array => [
                (int) $user->getKey() => $user->displayName(),
            ])
            ->all();
    }

    public static function filenamePreviewFromForm(Get $get, ?Document $record): string
    {
        $files = $get('file_path');
        $uploadCount = 0;

        if (is_array($files)) {
            $uploadCount = count(array_filter($files, fn ($path): bool => filled($path)));
        } elseif (filled($files)) {
            $uploadCount = 1;
        }

        $fileCount = $uploadCount > 0
            ? $uploadCount
            : max(1, $record?->attachedFilesCount() ?? 1);

        return SharepointDocumentUploader::filenamePreview(
            $record?->getKey(),
            $get('document_date') ?? $record?->document_date,
            $get('name') ?? $record?->name,
            $fileCount,
        );
    }

    public static function shouldAskApprovingPersons(DocumentStatus $previous, Document $document): bool
    {
        $status = $document->registryStatus();

        return $previous !== $status
            && $status->asksForApprovingPersons()
            && ! $previous->asksForApprovingPersons();
    }

    public static function alignRegistryStatusWithSignature(Document $document): Document
    {
        $status = $document->registryStatus();
        if ($status->asksForApprovingPersons() || $document->isApproved() || $document->awaitsDokobitSignature()) {
            return $document;
        }

        $mark = DocumentSignatureMark::tryFrom((string) $document->signature_mark);
        if ($mark === DocumentSignatureMark::Physical) {
            return static::changeRegistryStatus($document, DocumentStatus::PaperSigned);
        }

        if ($mark === DocumentSignatureMark::Electronic) {
            return static::changeRegistryStatus($document, DocumentStatus::Signed);
        }

        return $document;
    }

    public static function changeRegistryStatus(
        Document $record,
        DocumentStatus $status,
        mixed $changedAt = null,
        ?string $approvingPersons = null,
        ?array $approvingPersonIds = null,
    ): Document {
        $previous = $record->registryStatus();

        if ($approvingPersonIds !== null && ! $record->approvingPersonsAreLocked()) {
            $record->syncApprovingPersons($approvingPersonIds);
            $record->refresh();
        }

        if ($status === DocumentStatus::Approved && ! $record->isApproved()) {
            $user = auth()->user();
            if (! $user instanceof User || ! $record->currentUserCanApprove()) {
                throw new \RuntimeException('You cannot approve this document.');
            }

            if ($record->awaitsDokobitSignature()) {
                throw new \RuntimeException('Finish or cancel Dokobit signing before approving this document.');
            }

            $ok = false;

            if ($record->paymentReport !== null) {
                $ok = static::confirmPaymentReportDocument($record);
            } elseif ($record->dividendPaymentReport !== null) {
                $ok = static::confirmDividendPaymentReportDocument($record);
            } else {
                $ok = static::approveDocument($record, notify: false);
            }

            $record->refresh();

            if (! $ok) {
                throw new \RuntimeException('Approval was not completed.');
            }

            if (! $record->isApproved()) {
                if ($record->registryStatus() !== $previous) {
                    $record->forceFill(['status' => $previous->value])->save();
                }

                throw new \RuntimeException('Approval was not completed. Remaining confirmations are still required.');
            }
        }

        $at = filled($changedAt) ? Carbon::parse($changedAt) : now();

        return DocumentStatusService::apply(
            $record,
            $status,
            $at,
            $approvingPersons ?? $record->approving_persons,
            auth()->user() instanceof User ? auth()->user() : null,
            null,
        );
    }

    public static function approveDocument(Document $record, bool $notify = true): bool
    {
        $user = auth()->user();

        if ($user === null) {
            Notification::make()
                ->title('Not authenticated')
                ->danger()
                ->send();

            return false;
        }

        try {
            DocumentApprover::approve(
                $record,
                $user,
                (string) request()->ip(),
                (string) request()->userAgent(),
            );
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Approval failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        if ($notify) {
            Notification::make()
                ->title('Document approved and locked')
                ->success()
                ->send();
        }

        return true;
    }

    public static function confirmOrJoinDocumentApproval(Document $record): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            Notification::make()
                ->title('Not authenticated')
                ->danger()
                ->send();

            return false;
        }

        try {
            DocumentWorkflow::approveAsParticipant($record, $user);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Approval failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title('Your approval was recorded')
            ->success()
            ->send();

        return true;
    }

    public static function confirmDocumentApproval(Document $record): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            Notification::make()
                ->title('Not authenticated')
                ->danger()
                ->send();

            return false;
        }

        try {
            DocumentWorkflow::confirmApproval($record, $user);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Approval failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title('Your approval was recorded')
            ->success()
            ->send();

        return true;
    }

    public static function confirmPaymentReportDocument(Document $record): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            Notification::make()
                ->title('Not authenticated')
                ->danger()
                ->send();

            return false;
        }

        $report = $record->paymentReport;
        if ($report === null) {
            return false;
        }

        try {
            EmployeePaymentReportApprover::confirmBy($report, $user);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Approval failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title('Document approved')
            ->success()
            ->send();

        return true;
    }

    public static function confirmDividendPaymentReportDocument(Document $record): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            Notification::make()
                ->title('Not authenticated')
                ->danger()
                ->send();

            return false;
        }

        $report = $record->dividendPaymentReport;
        if ($report === null) {
            return false;
        }

        try {
            DividendPaymentReportApprover::confirmBy($report, $user);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Approval failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        }

        Notification::make()
            ->title('Document approved')
            ->success()
            ->send();

        return true;
    }

    public static function signDocument(Document $record, ?Component $livewire = null): mixed
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }

        if ($record->awaitsDokobitSignature()) {
            return static::resumeDokobitSigning($record, $user, $livewire);
        }

        try {
            $signing = DocumentDokobitSigner::start($record, [$user->getKey()], $user);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Could not start Dokobit signing')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        }

        $document = $signing->document?->fresh(['documentSigning.signers'])
            ?? $record->fresh(['documentSigning.signers']);

        Notification::make()
            ->title('Dokobit signing ready')
            ->success()
            ->send();

        if ($livewire !== null && $document !== null && method_exists($livewire, 'openDokobitSigningFrame')) {
            DokobitSigningUi::openForDocument($livewire, $document, $user);

            return null;
        }

        $url = DocumentDokobitSigner::openSigningUrl($document, $user);

        return filled($url) ? redirect()->away($url) : null;
    }

    public static function resumeDokobitSigning(Document $record, User $user, ?Component $livewire = null): mixed
    {
        if ($livewire !== null && method_exists($livewire, 'openDokobitSigningFrame')) {
            DokobitSigningUi::openForDocument(
                $livewire,
                $record->fresh(['documentSigning.signers', 'contractSigning.signers']),
                $user,
            );

            return null;
        }

        if ($record->documentSigning?->isPending()) {
            try {
                DocumentDokobitSigner::syncStatus($record->documentSigning);
                $record->refresh();
            } catch (\Throwable $exception) {
                Notification::make()
                    ->title('Could not refresh Dokobit status')
                    ->body($exception->getMessage())
                    ->warning()
                    ->send();
            }

            if ($record->isApproved()) {
                Notification::make()
                    ->title('Document signing completed')
                    ->success()
                    ->send();

                return null;
            }

            $url = DocumentDokobitSigner::openSigningUrl($record, $user);
            if (filled($url)) {
                return redirect()->away($url);
            }
        }

        if ($record->contractSigning?->isPending()) {
            try {
                EmployeeContractSigner::syncStatus($record->contractSigning);
                $record->refresh();
            } catch (\Throwable $exception) {
                Notification::make()
                    ->title('Could not refresh Dokobit status')
                    ->body($exception->getMessage())
                    ->warning()
                    ->send();
            }

            if ($record->isApproved()) {
                Notification::make()
                    ->title('Contract signing completed')
                    ->success()
                    ->send();

                return null;
            }

            $url = EmployeeContractSigner::openSigningUrl($record, $user);
            if (filled($url)) {
                return redirect()->away($url);
            }
        }

        Notification::make()
            ->title('Signing URL unavailable')
            ->body('No pending Dokobit signing link was found for this document.')
            ->warning()
            ->send();

        return null;
    }

    public static function userCanEditDocumentDates(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function userCanForceDeleteDocuments(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canEdit(Model $record): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return static::userCanForceDeleteDocuments()
            && $record instanceof Document
            && $record->trashed();
    }

    public static function canRestore(Model $record): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDocuments::route('/'),
            'create' => Pages\CreateDocument::route('/create'),
            'edit' => Pages\EditDocument::route('/{record}/edit'),
        ];
    }
}
