<?php

namespace App\Filament\Admin\Resources\DocumentTemplates;

use App\Models\DocumentTemplate;
use App\Support\DocumentTemplateAccess;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use UnitEnum;

class DocumentTemplateResource extends Resource
{
    protected static ?string $model = DocumentTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Document templates';

    protected static ?string $modelLabel = 'Document template';

    protected static ?string $pluralModelLabel = 'Document templates';

    protected static string|UnitEnum|null $navigationGroup = 'Employees & contracts';

    protected static ?int $navigationSort = 8;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\Placeholder::make('meta')
                    ->label('Template')
                    ->content(fn (?DocumentTemplate $record): string => $record
                        ? $record->name.' ('.$record->key.')'
                        : '—')
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('placeholders_help')
                    ->label('Placeholders / notes')
                    ->content(fn (?DocumentTemplate $record): string => $record === null
                        ? '—'
                        : (string) ($record->description ?: '—'))
                    ->columnSpanFull(),

                Section::make('Wording')
                    ->description('Edit LT/EN prose. Keep {{placeholders}} intact where listed above.')
                    ->schema(function (?DocumentTemplate $record): array {
                        if ($record === null) {
                            return [];
                        }

                        $components = [];
                        foreach ($record->fieldMap() as $field => $value) {
                            $long = preg_match('/(body|intro|point|note|footer|conditions|rule)/i', $field) === 1;
                            $components[] = Forms\Components\Textarea::make('fields.'.$field)
                                ->label(str_replace('_', ' ', $field))
                                ->rows($long ? 3 : 2)
                                ->required()
                                ->live(onBlur: true)
                                ->columnSpanFull();
                        }

                        return $components;
                    })
                    ->columnSpanFull(),

                Section::make('Preview')
                    ->description('Sample document wording with placeholders filled in.')
                    ->schema([
                        Forms\Components\ViewField::make('fields_preview')
                            ->label('')
                            ->view('filament.admin.components.document-template-preview')
                            ->viewData(fn (Get $get): array => [
                                'fields' => is_array($get('fields')) ? $get('fields') : [],
                            ])
                            ->dehydrated(false)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('key')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('category')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'employee' => 'Employee / employer',
                        'financial' => 'Financial',
                        default => $state,
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([]);
    }

    public static function canViewAny(): bool
    {
        return DocumentTemplateAccess::canManage();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return DocumentTemplateAccess::canManage();
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDocumentTemplates::route('/'),
            'edit' => Pages\EditDocumentTemplate::route('/{record}/edit'),
        ];
    }
}
