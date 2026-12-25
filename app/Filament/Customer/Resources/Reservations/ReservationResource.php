<?php

namespace App\Filament\Customer\Resources\Reservations;

use App\Enums\ReservationStatus;
use App\Filament\Customer\Resources\Orders\OrderResource as CustomerOrderResource;
use App\Models\Product;
use App\Models\Reservation;
use App\Services\ReservationService;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ReservationResource extends Resource
{
    protected static ?string $model = Reservation::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bookmark';

    protected static ?string $navigationLabel = 'My reservations';

    protected static ?string $modelLabel = 'Reservation';

    protected static ?string $pluralModelLabel = 'My reservations';

    protected static string|UnitEnum|null $navigationGroup = 'Orders';

    protected static ?int $navigationSort = 2;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('Reservation #')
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
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('confirm')
                    ->label('Submit order')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Submit reserved items as an order?')
                    ->modalDescription('This creates a pending order. You can edit it for 2 hours.')
                    ->visible(fn (Reservation $record): bool => $record->isCustomerConfirmable())
                    ->action(function (Reservation $record): void {
                        $order = app(ReservationService::class)->convertToPending($record, auth()->user());

                        Notification::make()
                            ->title('Order submitted')
                            ->body('Order #'.$order->id.' is pending. You can edit it for 2 hours.')
                            ->success()
                            ->send();

                        redirect(CustomerOrderResource::getUrl('edit', ['record' => $order]));
                    }),
                Action::make('cancel')
                    ->label('Cancel')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Reservation $record): bool => $record->isOpen())
                    ->action(function (Reservation $record): void {
                        app(ReservationService::class)->cancel($record, notifyCustomer: false);

                        Notification::make()
                            ->title('Reservation cancelled')
                            ->success()
                            ->send();
                    }),
            ])
            ->emptyStateHeading('No reservations')
            ->emptyStateDescription('Upcoming products you order are saved here until they arrive in stock.');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('user_id', auth()->id())
            ->with(['items.product']);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->hasRole('customer') ?? false;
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
