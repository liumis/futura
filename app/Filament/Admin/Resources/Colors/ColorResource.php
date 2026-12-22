<?php

namespace App\Filament\Admin\Resources\Colors;

use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Models\Color;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ColorResource extends Resource
{
    protected static ?string $model = Color::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-swatch';

    protected static ?string $navigationLabel = 'Colors';

    protected static ?string $modelLabel = 'Color';

    protected static ?string $pluralModelLabel = 'Colors';

    protected static string|UnitEnum|null $navigationGroup = 'Products and orders';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\Select::make('collection_id')
                    ->relationship('collection', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->label('Collection'),

                Forms\Components\TextInput::make('color_code')
                    ->required()
                    ->maxLength(255)
                    ->label('Color code'),

                Forms\Components\TextInput::make('color_name')
                    ->required()
                    ->maxLength(255)
                    ->label('Color name'),

                Forms\Components\TextInput::make('recommended_stock')
                    ->label('Recommended stock')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(200)
                    ->suffix('m')
                    ->required()
                    ->helperText('Target stock level in meters. Used later for low-stock alerts.'),

                Forms\Components\TextInput::make('default_order')
                    ->label('Default order')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(10)
                    ->suffix('rolls')
                    ->required()
                    ->helperText('Default order quantity in rolls (items), used by Auto order.'),

                Forms\Components\Toggle::make('auto_checked_order')
                    ->label('Auto checked order')
                    ->default(true)
                    ->helperText('Auto order checks this color by default only when this is on. If this is off, the color still appears unchecked in the order cart.'),

                Forms\Components\ColorPicker::make('hex')
                    ->label('Real color')
                    ->hex()
                    ->nullable()
                    ->helperText('Used on stock charts. Run colors:fill-hex or use “Fill hex from images” to autofill from the swatch.'),

                Forms\Components\FileUpload::make('image')
                    ->label('Image')
                    ->image()
                    ->disk(Color::storageDisk())
                    ->directory('colors')
                    ->visibility('public')
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                    ->maxSize(5120)
                    ->helperText('Maximum upload size: 5 MB.')
                    ->fetchFileInformation(false)
                    ->imageEditor()
                    ->downloadable()
                    ->openable()
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image')
                    ->label('Image')
                    ->disk(Color::storageDisk())
                    ->visibility(Color::storageDisk() === 's3' ? 'private' : 'public')
                    ->checkFileExistence(false)
                    ->square()
                    ->size(40),

                Tables\Columns\ColorColumn::make('hex')
                    ->label('Real color')
                    ->copyable()
                    ->placeholder('—'),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('collection.name')
                        ->searchable()
                        ->sortable()
                        ->label('Collection'),
                    'collection',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('color_name')
                        ->searchable()
                        ->sortable()
                        ->label('Color name'),
                    'color_name',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('color_code')
                        ->searchable()
                        ->sortable()
                        ->label('Color code'),
                    'color_code',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('recommended_stock')
                        ->label('Recommended stock (m)')
                        ->alignEnd()
                        ->sortable(),
                    'recommended_stock',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('default_order')
                        ->label('Default order (rolls)')
                        ->alignEnd()
                        ->sortable(),
                    'default_order',
                ),

                Tables\Columns\ToggleColumn::make('auto_checked_order')
                    ->label('Auto checked order')
                    ->sortable()
                    ->tooltip('Auto order checks this color by default only when this is on.'),

                Tables\Columns\TextColumn::make('products_count')
                    ->counts('products')
                    ->label('Products')
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('collection_id')
                    ->label('')
                    ->relationship('collection', 'name')
                    ->searchable()
                    ->placeholder('Collection: All')
                    ->preload(),

                Tables\Filters\TernaryFilter::make('auto_checked_order')
                    ->label('Auto checked order')
                    ->placeholder('All')
                    ->trueLabel('Checked')
                    ->falseLabel('Unchecked'),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->paginationPageOptions([20, 50, 100])
            ->defaultPaginationPageOption(50);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('collection')->withCount('products');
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
            'index' => Pages\ListColors::route('/'),
            'create' => Pages\CreateColor::route('/create'),
            'edit' => Pages\EditColor::route('/{record}/edit'),
        ];
    }
}
