<?php

namespace App\Filament\Admin\Resources\DocumentTypes;

use App\Enums\DocumentTypeRequiredSigner;
use App\Enums\DocumentTypeWorkflowMode;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Models\DocumentType;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class DocumentTypeResource extends Resource
{
    protected static ?string $model = DocumentType::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Document types';

    protected static ?string $modelLabel = 'Document type';

    protected static ?string $pluralModelLabel = 'Document types';

    protected static string|UnitEnum|null $navigationGroup = 'Documents';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\TextInput::make('name')
                    ->label('Document type')
                    ->required()
                    ->maxLength(255),

                Forms\Components\Toggle::make('group_by_year')
                    ->label('Group document to Year folders')
                    ->helperText('Stores documents under a year folder (from document date), e.g. documents/Type/2026/.')
                    ->default(false),

                Forms\Components\TextInput::make('periodical_signature_months')
                    ->label('Revalidate in (months)')
                    ->numeric()
                    ->minValue(0)
                    ->nullable()
                    ->default(0)
                    ->live()
                    ->helperText('0 = no periodical signature. 1+ = renewal period in months.'),

                Forms\Components\Toggle::make('confirmation_attachment_required')
                    ->label('Attachment required on confirm')
                    ->default(false)
                    ->visible(fn (Get $get): bool => ((int) ($get('periodical_signature_months') ?? 0)) > 0)
                    ->helperText('User must upload a copy or photo when confirming (e.g. medical check certificate).'),

                Forms\Components\Select::make('workflow_mode')
                    ->label('Workflow')
                    ->options(DocumentTypeWorkflowMode::options())
                    ->default(DocumentTypeWorkflowMode::None->value)
                    ->required()
                    ->native(false)
                    ->live()
                    ->helperText('Choose signature or approval — not both. Required people apply to the selected mode.'),

                Forms\Components\Select::make('required_signers')
                    ->label('Required people')
                    ->options(DocumentTypeRequiredSigner::options())
                    ->multiple()
                    ->native(false)
                    ->searchable()
                    ->visible(fn (Get $get): bool => in_array(
                        (string) ($get('workflow_mode') ?? ''),
                        [
                            DocumentTypeWorkflowMode::Signature->value,
                            DocumentTypeWorkflowMode::Approval->value,
                        ],
                        true,
                    ))
                    ->helperText('Who must sign or approve for this document type.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('name')
                        ->label('Document type')
                        ->searchable()
                        ->sortable(),
                    'name',
                ),

                Tables\Columns\TextColumn::make('documents_count')
                    ->label('Documents')
                    ->counts('documents')
                    ->numeric()
                    ->alignEnd()
                    ->sortable()
                    ->url(fn (DocumentType $record): ?string => ($record->documents_count ?? 0) > 0
                        ? self::documentsListUrl($record)
                        : null)
                    ->color(fn (DocumentType $record): ?string => ($record->documents_count ?? 0) > 0 ? 'primary' : null)
                    ->tooltip(fn (DocumentType $record): ?string => ($record->documents_count ?? 0) > 0
                        ? 'Open documents of this type'
                        : null),

                Tables\Columns\ToggleColumn::make('group_by_year')
                    ->label('Year folder')
                    ->sortable(),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('periodical_signature_months')
                        ->label('Revalidate in (months)')
                        ->formatStateUsing(fn (mixed $state): string => filled($state) ? (string) (int) $state : '—')
                        ->placeholder('—')
                        ->alignCenter()
                        ->sortable(),
                    'periodical_signature_months',
                ),

                Tables\Columns\ToggleColumn::make('confirmation_attachment_required')
                    ->label('Upload on confirm')
                    ->alignCenter()
                    ->disabled(fn (DocumentType $record): bool => ((int) ($record->periodical_signature_months ?? 0)) <= 0)
                    ->updateStateUsing(function (DocumentType $record, mixed $state): bool {
                        if (((int) ($record->periodical_signature_months ?? 0)) <= 0) {
                            $record->update(['confirmation_attachment_required' => false]);

                            return false;
                        }

                        $record->update(['confirmation_attachment_required' => (bool) $state]);

                        return (bool) $state;
                    })
                    ->toggleable(),

                Tables\Columns\SelectColumn::make('workflow_mode')
                    ->label('Workflow')
                    ->options(DocumentTypeWorkflowMode::options())
                    ->selectablePlaceholder(false)
                    ->getStateUsing(fn (DocumentType $record): string => $record->workflowMode()->value)
                    ->updateStateUsing(function (DocumentType $record, mixed $state): string {
                        $mode = DocumentTypeWorkflowMode::tryFrom((string) $state)
                            ?? DocumentTypeWorkflowMode::None;
                        $record->applyWorkflowMode($mode);

                        return $record->fresh()?->workflowMode()->value
                            ?? DocumentTypeWorkflowMode::None->value;
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query
                            ->orderBy('signature_required', $direction)
                            ->orderBy('approval_required', $direction);
                    }),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('required_signers_label')
                        ->label('People')
                        ->getStateUsing(function (DocumentType $record): string {
                            $labels = array_values(array_unique($record->requiredSignerLabels()));

                            return $labels === [] ? '—' : implode(', ', $labels);
                        })
                        ->placeholder('—')
                        ->wrap()
                        ->toggleable(),
                    'required_signers',
                    when: fn (DocumentType $record): bool => $record->requiresAssignedPeople(),
                    title: 'Double-click to edit required people',
                ),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function mutateWorkflowFormDataBeforeFill(array $data, ?DocumentType $record): array
    {
        $data['workflow_mode'] = $record?->workflowMode()->value
            ?? DocumentTypeWorkflowMode::None->value;
        unset($data['signature_required'], $data['approval_required']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function mutateWorkflowFormDataBeforeSave(array $data): array
    {
        $mode = DocumentTypeWorkflowMode::tryFrom((string) ($data['workflow_mode'] ?? ''))
            ?? DocumentTypeWorkflowMode::None;
        unset($data['workflow_mode']);

        return array_merge($data, $mode->toFlags());
    }

    public static function documentsListUrl(DocumentType $type): string
    {
        return DocumentResource::getUrl('index', [
            'type' => (string) $type->getKey(),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('documents');
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canEdit($record): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canDelete($record): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDocumentTypes::route('/'),
            'create' => Pages\CreateDocumentType::route('/create'),
            'edit' => Pages\EditDocumentType::route('/{record}/edit'),
        ];
    }
}
