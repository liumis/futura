<?php

namespace App\Filament\Admin\Resources\DocumentTemplates;

use App\Models\DocumentTemplate;
use App\Support\DocumentTemplateAccess;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms;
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
                    ->label('Placeholders')
                    ->content(fn (?DocumentTemplate $record): string => (string) ($record?->description ?? '—'))
                    ->columnSpanFull(),

                Section::make('Leave request (Prašymas)')
                    ->visible(fn (?DocumentTemplate $record): bool => $record?->key === DocumentTemplate::KEY_LEAVE_REQUEST_PRASYMAS)
                    ->schema([
                        Forms\Components\TextInput::make('fields.addressee_lt')
                            ->label('Addressee (LT)')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('fields.addressee_en')
                            ->label('Addressee (EN)')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('fields.title_lt_annual')
                            ->label('Title annual (LT)')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('fields.title_en_annual')
                            ->label('Title annual (EN)')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('fields.title_lt_other')
                            ->label('Title other (LT)')
                            ->helperText('Use {{leave_type}}')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('fields.title_en_other')
                            ->label('Title other (EN)')
                            ->helperText('Use {{leave_type}}')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.body_lt_annual')
                            ->label('Body annual (LT)')
                            ->helperText('{{days_phrase}}, {{from}}, {{to}}')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.body_en_annual')
                            ->label('Body annual (EN)')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.body_lt_other')
                            ->label('Body other (LT)')
                            ->helperText('{{leave_type}}, {{days_phrase}}, {{from}}, {{to}}')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.body_en_other')
                            ->label('Body other (EN)')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.payment_with_salary_lt')
                            ->label('Pay with salary (LT)')
                            ->helperText('{{salary_month}}')
                            ->rows(2)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.payment_with_salary_en')
                            ->label('Pay with salary (EN)')
                            ->rows(2)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.payment_before_leave_lt')
                            ->label('Pay before leave (LT)')
                            ->rows(2)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.payment_before_leave_en')
                            ->label('Pay before leave (EN)')
                            ->rows(2)
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make('Leave order (Įsakymas)')
                    ->visible(fn (?DocumentTemplate $record): bool => $record?->key === DocumentTemplate::KEY_LEAVE_REQUEST_ISAKYMAS)
                    ->schema([
                        Forms\Components\TextInput::make('fields.heading_lt')
                            ->label('Heading (LT)')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('fields.heading_en')
                            ->label('Heading (EN)')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\Textarea::make('fields.intro_lt')
                            ->label('Intro (LT)')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.intro_en')
                            ->label('Intro (EN)')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.point1_lt')
                            ->label('Point 1 (LT)')
                            ->helperText('{{employee}}, {{position_suffix}}, {{leave_type}}, {{from}}, {{to}}')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.point1_en')
                            ->label('Point 1 (EN)')
                            ->rows(3)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.point2_lt')
                            ->label('Point 2 (LT)')
                            ->rows(2)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('fields.point2_en')
                            ->label('Point 2 (EN)')
                            ->rows(2)
                            ->required()
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('fields.position_suffix_lt')
                            ->label('Position suffix (LT)')
                            ->helperText('Filled only when position exists. Use {{position}}.')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('fields.position_suffix_en')
                            ->label('Position suffix (EN)')
                            ->required()
                            ->maxLength(255),
                    ])
                    ->columns(2),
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
                    ->sortable(),
                Tables\Columns\TextColumn::make('category')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'employee' => 'Employee / employer docs',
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
