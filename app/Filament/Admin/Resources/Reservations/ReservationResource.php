<?php

namespace App\Filament\Admin\Resources\Reservations;

use App\Enums\ReservationStatus;
use App\Models\Product;
use App\Models\Reservation;
use App\Services\ReservationService;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ReservationResource extends Resource
{
    protected static ?string $model = Reservation::class;

    protected static ?string $slug = 'customer-reservations';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bookmark';

    protected static ?string $navigationLabel = 'Customer reservations';

    protected static ?string $modelLabel = 'Customer reservation';

    protected static ?string $pluralModelLabel = 'Customer reservations';

    protected static string|UnitEnum|null $navigationGroup = 'Products and orders';

    protected static ?int $navigationSort = 3;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('Reservation #')
                    ->sortable(),
                Tables\Columns\TextColumn::make('user.company_name')
                    ->label('Customer')
                    ->placeholder(function (Reservation $record): string {
                        $user = $record->user;

                        return $user instanceof \App\Models\User ? (string) $user->name : '—';
                    })
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => ReservationStatus::fromMixed($state)?->label() ?? (string) $state)
                    ->color(fn (mixed $state): string => ReservationStatus::fromMixed($state)?->color() ?? 'gray')
                    ->sortable(),
                Tables\Columns\TextColumn::make('items_summary')
                    ->label('Products')
                    ->getStateUsing(function (Reservation $record): string {
                        $record->loadMissing('items.product');

                        return $record->items
                            ->map(function ($item): string {
                                if (! $item instanceof \App\Models\ReservationItem) {
                                    return '';
                                }

                                $product = $item->product;
                                $code = $product instanceof Product
                                    ? $product->oldSystemCode()
                                    : '#'.$item->product_id;

                                return trim($code.' × '.$item->amount);
                            })
                            ->filter()
                            ->implode(', ');
                    })
                    ->wrap(),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Total')
                    ->formatStateUsing(fn ($state): string => Money::format($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('expires_at')
                    ->label('Confirm by')
                    ->dateTime('Y-m-d H:i')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('order_id')
                    ->label('Order #')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        'reserved' => 'Reserved',
                        'ready' => 'Ready',
                        'converted' => 'Pending order',
                        'cancelled' => 'Cancelled',
                    ])
                    ->native(false),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('cancel')
                    ->label('Cancel')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Reservation $record): bool => $record->isOpen())
                    ->action(function (Reservation $record): void {
                        app(ReservationService::class)->cancel($record, notifyCustomer: true);

                        Notification::make()
                            ->title('Reservation cancelled')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user', 'items.product']);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReservations::route('/'),
        ];
    }
}
