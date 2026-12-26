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
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

class ReservationResource extends Resource
{
    protected static ?string $model = Reservation::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bookmark';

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
                Tables\Columns\TextColumn::make('item_count')
                    ->label('Items')
                    ->getStateUsing(fn (Reservation $record): int => $record->itemCount()),
                Tables\Columns\TextColumn::make('pallet_count')
                    ->label('Pallets')
                    ->getStateUsing(fn (Reservation $record): int => $record->palletCount()),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Total')
                    ->formatStateUsing(fn ($state): string => Money::format($state))
                    ->sortable(),
                Tables\Columns\TextColumn::make('expires_at')
                    ->label('Reserved till')
                    ->formatStateUsing(fn (mixed $state, Reservation $record): string => $record->reservedUntilLabel())
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('quick_view')
                    ->label('Details')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (Reservation $record): string => 'Reservation #'.$record->id)
                    ->modalContent(fn (Reservation $record): Htmlable => new HtmlString(
                        view('filament.admin.components.reservation-items-quick-view', [
                            'reservation' => $record->loadMissing(['items.product.color.collection', 'items.product.productType', 'user']),
                            'showCustomer' => false,
                        ])->render()
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalWidth('5xl'),
                Action::make('confirm')
                    ->label('Submit order')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->modalHeading('Submit order')
                    ->modalDescription('This creates a pending order. You can edit it for 2 hours.')
                    ->modalSubmitActionLabel('Confirm')
                    ->schema([
                        Forms\Components\Textarea::make('warehouse_comment')
                            ->label('Comment')
                            ->rows(3)
                            ->maxLength(5000),
                    ])
                    ->fillForm(fn (Reservation $record): array => [
                        'warehouse_comment' => (string) ($record->warehouse_comment ?? ''),
                    ])
                    ->visible(fn (Reservation $record): bool => $record->isCustomerConfirmable())
                    ->action(function (Reservation $record, array $data): void {
                        $comment = isset($data['warehouse_comment']) ? (string) $data['warehouse_comment'] : null;
                        $order = app(ReservationService::class)->convertToPending($record, auth()->user(), $comment);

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
            ->emptyStateDescription('Reserved products are held here for 48 working hours.');
    }

    public static function getNavigationLabel(): string
    {
        return 'My reservations ('.static::activeCount().')';
    }

    public static function activeCount(): int
    {
        $userId = auth()->id();

        if ($userId === null) {
            return 0;
        }

        return Reservation::query()
            ->where('user_id', $userId)
            ->whereIn('status', [
                ReservationStatus::Reserved,
                ReservationStatus::Ready,
            ])
            ->count();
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
