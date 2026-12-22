<?php

namespace App\Filament\Admin\Resources\Collections;

use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Models\Collection;
use App\Models\OriginCountry;
use App\Models\Warehouse;
use App\Support\Money;
use App\Support\UploadLimits;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

class CollectionResource extends Resource
{
    protected static ?string $model = Collection::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationLabel = 'Collections';

    protected static ?string $modelLabel = 'Collection';

    protected static ?string $pluralModelLabel = 'Collections';

    protected static string|UnitEnum|null $navigationGroup = 'Products and orders';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\Select::make('supplier_id')
                    ->label('Supplier')
                    ->relationship('supplier', 'name')
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required(),

                Forms\Components\Select::make('warehouse_id')
                    ->label('Warehouse')
                    ->relationship('warehouse', 'name')
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required()
                    ->default(fn (): ?int => Warehouse::query()->where('is_default', true)->value('id')
                        ?? Warehouse::query()->orderBy('name')->value('id')),

                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('price')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->label('Price/m'),

                Forms\Components\TextInput::make('cost')
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->default(0)
                    ->label('Cost/m'),

                Forms\Components\Select::make('country_of_origin')
                    ->label('Country of origin')
                    ->options(OriginCountry::options())
                    ->searchable()
                    ->preload(),

                Forms\Components\Textarea::make('warehouse_note')
                    ->label('Warehouse note')
                    ->rows(3)
                    ->columnSpanFull()
                    ->helperText('Included in warehouse / fulfillment emails when this collection is ordered.'),

                Forms\Components\Toggle::make('auto_checked_order')
                    ->label('Auto checked order')
                    ->default(true)
                    ->helperText('Auto order checks colors from this collection by default only when this is on. Other must-order colors still appear unchecked in the order cart.'),

                Section::make('Product documents')
                    ->description('Files about this collection. Stored on SharePoint in collections/{id}-{name}.')
                    ->columnSpanFull()
                    ->schema([
                        Forms\Components\Placeholder::make('existing_collection_files')
                            ->label('Uploaded documents')
                            ->content(function (?Collection $record): HtmlString {
                                if ($record === null || ! $record->hasSharepointFiles()) {
                                    return new HtmlString('<span class="text-sm text-gray-500">No documents on SharePoint yet.</span>');
                                }

                                $items = [];
                                foreach ($record->sharepointFileLinks() as $file) {
                                    $name = e($file['name']);
                                    $url = filled($file['url'] ?? null) ? e((string) $file['url']) : null;
                                    $items[] = $url
                                        ? '<li><a href="'.$url.'" target="_blank" rel="noopener" class="text-primary-600 hover:underline dark:text-primary-400">'.$name.'</a></li>'
                                        : '<li>'.$name.'</li>';
                                }

                                return new HtmlString(
                                    '<ul class="list-disc space-y-1 ps-5 text-sm text-gray-700 dark:text-gray-200">'.implode('', $items).'</ul>'
                                );
                            })
                            ->visible(fn (?Collection $record): bool => $record !== null),

                        Forms\Components\FileUpload::make('documents')
                            ->label(fn (?Collection $record): string => ($record?->hasSharepointFiles() ?? false)
                                ? 'Add documents'
                                : 'Documents')
                            ->disk('public')
                            ->directory('collections/tmp')
                            ->visibility('public')
                            ->multiple()
                            ->maxSize(UploadLimits::MAX_KILOBYTES)
                            ->helperText(UploadLimits::withExistingNote(
                                'Stored on SharePoint under collections/{id}-{name}. The temporary upload is removed after save.',
                            ))
                            ->downloadable(false)
                            ->openable(false),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('supplier.name')
                        ->label('Supplier')
                        ->searchable()
                        ->sortable()
                        ->placeholder('—'),
                    'supplier',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('warehouse.name')
                        ->label('Warehouse')
                        ->searchable()
                        ->sortable()
                        ->placeholder('—'),
                    'warehouse',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('name')
                        ->searchable()
                        ->sortable()
                        ->formatStateUsing(fn (string $state, Collection $record): string => $state.' ('.$record->colors_count.')'),
                    'name',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('price')
                        ->label('Price/m')
                        ->formatStateUsing(fn (mixed $state): string => Money::format($state))
                        ->alignEnd()
                        ->sortable(),
                    'price',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('cost')
                        ->label('Cost/m')
                        ->formatStateUsing(fn (mixed $state): string => Money::format($state))
                        ->alignEnd()
                        ->sortable(),
                    'cost',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('country_of_origin')
                        ->label('Country of origin')
                        ->placeholder('—')
                        ->searchable()
                        ->sortable()
                        ->toggleable(),
                    'country_of_origin',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('warehouse_note')
                        ->label('Warehouse note')
                        ->placeholder('—')
                        ->limit(40)
                        ->tooltip(fn (?string $state): ?string => filled($state) ? (string) $state : null)
                        ->toggleable(),
                    'warehouse_note',
                ),

                Tables\Columns\ToggleColumn::make('auto_checked_order')
                    ->label('Auto checked order')
                    ->sortable()
                    ->tooltip('Auto order checks this collection by default only when this is on.'),

                Tables\Columns\TextColumn::make('sharepoint_files')
                    ->label('Documents')
                    ->getStateUsing(fn (Collection $record): string => $record->hasSharepointFiles()
                        ? (string) count($record->sharepointFileLinks())
                        : '—')
                    ->alignCenter()
                    ->toggleable(),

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
                SelectFilter::make('warehouse_id')
                    ->label('Warehouse')
                    ->relationship('warehouse', 'name')
                    ->searchable()
                    ->preload(),

                TernaryFilter::make('auto_checked_order')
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
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('colors');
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
            'index' => Pages\ListCollections::route('/'),
            'create' => Pages\CreateCollection::route('/create'),
            'edit' => Pages\EditCollection::route('/{record}/edit'),
        ];
    }
}
