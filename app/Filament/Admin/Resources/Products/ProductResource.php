<?php

namespace App\Filament\Admin\Resources\Products;

use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductType;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use UnitEnum;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Products';

    protected static ?string $modelLabel = 'Product';

    protected static ?string $pluralModelLabel = 'Products';

    protected static string|UnitEnum|null $navigationGroup = 'Products and orders';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\Select::make('product_type_id')
                    ->label('Product type')
                    ->relationship('productType', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->live()
                    ->native(false)
                    ->default(fn (): ?int => ProductType::artificialLeatherId())
                    ->createOptionForm([
                        Forms\Components\TextInput::make('name')
                            ->label('Name')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                                if (filled($get('key'))) {
                                    return;
                                }

                                $set('key', filled($state) ? Str::slug($state, '_') : null);
                            }),
                        Forms\Components\TextInput::make('key')
                            ->label('Key')
                            ->required()
                            ->maxLength(255)
                            ->unique(ProductType::class, 'key')
                            ->helperText('Internal key (e.g. artificial_leather). Cannot be changed later.'),
                        Forms\Components\Toggle::make('requires_color')
                            ->label('Requires collection & color')
                            ->helperText('When off, products are single-level (no collection or color).')
                            ->default(true),
                    ])
                    ->createOptionModalHeading('New product type')
                    ->createOptionUsing(function (array $data): int {
                        $type = ProductType::query()->create([
                            'name' => trim((string) ($data['name'] ?? '')),
                            'key' => trim((string) ($data['key'] ?? '')),
                            'requires_color' => (bool) ($data['requires_color'] ?? true),
                        ]);

                        return (int) $type->getKey();
                    }),

                Forms\Components\Select::make('color_id')
                    ->relationship(
                        'color',
                        'color_name',
                        fn (Builder $query) => $query->with('collection')->orderBy('collection_id')->orderBy('color_code'),
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Color $color): string => sprintf(
                            '%s · %s (%s)',
                            $color->collection?->name ?? '—',
                            $color->color_name,
                            $color->color_code,
                        ),
                    )
                    ->searchable(['color_name', 'color_code'])
                    ->preload()
                    ->required(fn (Get $get): bool => self::typeRequiresColor($get('product_type_id')))
                    ->visible(fn (Get $get): bool => self::typeRequiresColor($get('product_type_id')))
                    ->label('Color')
                    ->createOptionForm([
                        Forms\Components\Select::make('collection_id')
                            ->label('Collection')
                            ->options(fn (): array => Collection::query()
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->required()
                            ->native(false)
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')
                                    ->label('Name')
                                    ->required()
                                    ->maxLength(255),
                            ])
                            ->createOptionModalHeading('New collection')
                            ->createOptionUsing(function (array $data): int {
                                $collection = Collection::query()->create([
                                    'name' => trim((string) ($data['name'] ?? '')),
                                ]);

                                return (int) $collection->getKey();
                            }),
                        Forms\Components\TextInput::make('color_code')
                            ->label('Color code')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('color_name')
                            ->label('Color name')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('recommended_stock')
                            ->label('Recommended stock')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(200)
                            ->suffix('m')
                            ->required(),
                        Forms\Components\TextInput::make('default_order')
                            ->label('Default order')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(10)
                            ->suffix('rolls')
                            ->required(),
                        Forms\Components\Toggle::make('auto_checked_order')
                            ->label('Auto checked order')
                            ->default(true),
                        Forms\Components\ColorPicker::make('hex')
                            ->label('Real color')
                            ->hex()
                            ->nullable(),
                    ])
                    ->createOptionModalHeading('New color')
                    ->createOptionUsing(function (array $data): int {
                        $color = Color::query()->create([
                            'collection_id' => (int) $data['collection_id'],
                            'color_code' => trim((string) ($data['color_code'] ?? '')),
                            'color_name' => trim((string) ($data['color_name'] ?? '')),
                            'recommended_stock' => (int) ($data['recommended_stock'] ?? 200),
                            'default_order' => (int) ($data['default_order'] ?? 10),
                            'auto_checked_order' => (bool) ($data['auto_checked_order'] ?? true),
                            'hex' => filled($data['hex'] ?? null) ? (string) $data['hex'] : null,
                        ]);

                        return (int) $color->getKey();
                    }),

                Forms\Components\TextInput::make('name')
                    ->label(fn (Get $get): string => self::typeRequiresColor($get('product_type_id')) ? 'Size (m)' : 'Name')
                    ->required()
                    ->maxLength(255)
                    ->rules(fn (Get $get): array => self::typeRequiresColor($get('product_type_id'))
                        ? ['numeric', 'min:0']
                        : ['string', 'max:255'])
                    ->default('20'),

                Forms\Components\TextInput::make('product_code')
                    ->required()
                    ->maxLength(255)
                    ->label('Product code'),

                Forms\Components\TextInput::make('alternative_code')
                    ->maxLength(255)
                    ->label('Alternative code'),

                Forms\Components\TextInput::make('dsv_code')
                    ->maxLength(255)
                    ->label('DSV code'),

                Forms\Components\TextInput::make('cost')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->default(0)
                    ->label(fn (Get $get): string => self::typeRequiresColor($get('product_type_id')) ? 'Cost/m' : 'Cost'),

                Forms\Components\TextInput::make('weight')
                    ->label(fn (Get $get): string => self::typeRequiresColor($get('product_type_id')) ? 'Weight kg/m' : 'Weight (kg)')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.0001),

                Forms\Components\TextInput::make('tube_weight')
                    ->label('Tube / tūta (kg)')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.0001),

                Forms\Components\TextInput::make('box_weight')
                    ->label('Box / dėžė (kg)')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.0001),

                Forms\Components\TextInput::make('bag_weight')
                    ->label('Bag / maišas (kg)')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.0001),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('productType.name')
                    ->searchable()
                    ->sortable()
                    ->label('Type')
                    ->toggleable(isToggledHiddenByDefault: true),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('color.collection.name')
                        ->searchable()
                        ->sortable()
                        ->placeholder('—')
                        ->label('Collection'),
                    'collection',
                    fn (Product $record): bool => $record->color_id !== null,
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('color.color_name')
                        ->searchable()
                        ->sortable()
                        ->placeholder('—')
                        ->label('Color name'),
                    'color_name',
                    fn (Product $record): bool => $record->color_id !== null,
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('color.color_code')
                        ->searchable()
                        ->sortable()
                        ->placeholder('—')
                        ->label('Color code'),
                    'color_code',
                    fn (Product $record): bool => $record->color_id !== null,
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('name')
                        ->searchable()
                        ->sortable()
                        ->label('Name / Size (m)'),
                    'name',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('product_code')
                        ->searchable()
                        ->sortable()
                        ->label('Product code'),
                    'product_code',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('cost')
                        ->label('Price')
                        ->alignEnd()
                        ->sortable()
                        ->formatStateUsing(fn ($state): string => Money::format((float) ($state ?? 0), 2)),
                    'cost',
                ),

                Tables\Columns\TextColumn::make('weight')
                    ->label('Weight')
                    ->alignEnd()
                    ->sortable()
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state): string => $state === null || $state === ''
                        ? '—'
                        : rtrim(rtrim(number_format((float) $state, 4, '.', ''), '0'), '.')),

                Tables\Columns\TextColumn::make('tube_weight')
                    ->label('Tūta')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('box_weight')
                    ->label('Dėžė')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('bag_weight')
                    ->label('Maišas')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('alternative_code')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->label('Alternative code')
                    ->toggleable(isToggledHiddenByDefault: true),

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
                Tables\Filters\SelectFilter::make('product_type_id')
                    ->label('')
                    ->relationship('productType', 'name')
                    ->searchable()
                    ->placeholder('Type: All')
                    ->preload(),

                Tables\Filters\SelectFilter::make('collection')
                    ->label('')
                    ->relationship('color.collection', 'name')
                    ->searchable()
                    ->placeholder('Collection: All')
                    ->preload(),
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
        return parent::getEloquentQuery()->with(['productType', 'color.collection']);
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
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }

    private static function typeRequiresColor(mixed $productTypeId): bool
    {
        if (blank($productTypeId)) {
            return true;
        }

        $type = ProductType::query()->find($productTypeId);

        return $type === null || (bool) $type->requires_color;
    }
}
