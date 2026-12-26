<?php

namespace App\Filament\Customer\Resources\Orders;

use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\OrderResource as AdminOrderResource;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $modelLabel = 'Order';

    protected static ?string $pluralModelLabel = 'My orders';

    protected static string|UnitEnum|null $navigationGroup = 'Orders';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return AdminOrderResource::form($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('Order #')
                    ->sortable(),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->sortable(),

                Tables\Columns\TextColumn::make('pending_edit_time_left')
                    ->label('Time left')
                    ->getStateUsing(fn (Order $record): string => $record->pendingEditTimeLeftLabel()),

                Tables\Columns\TextColumn::make('pending_auto_confirm_at')
                    ->label('Auto confirmed')
                    ->getStateUsing(fn (Order $record): string => $record->pendingAutoConfirmAtLabel()),

                Tables\Columns\TextColumn::make('item_count')
                    ->label('Items')
                    ->getStateUsing(fn (Order $record): int => $record->itemCount()),

                Tables\Columns\TextColumn::make('pallets')
                    ->label('Pallets')
                    ->getStateUsing(fn (Order $record): int => $record->palletCount()),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Total')
                    ->formatStateUsing(fn ($state): string => Money::format($state))
                    ->tooltip(function (Order $record): ?HtmlString {
                        $html = AdminOrderResource::buildOrderLinesTooltipHtml($record);

                        return $html !== null ? new HtmlString($html) : null;
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('tracking_number')
                    ->label('Tracking')
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('order_date')
                    ->label('Order date')
                    ->date()
                    ->sortable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('order_date')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from')
                            ->label('From')
                            ->native(false),
                        DatePicker::make('until')
                            ->label('Until')
                            ->native(false),
                    ])
                    ->columns(2)
                    ->query(function (Builder $query, array $data): void {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;

                        if (blank($from) && blank($until)) {
                            return;
                        }

                        $date = 'COALESCE(DATE(order_date), DATE(created_at))';

                        if (filled($from)) {
                            $query->whereRaw($date.' >= ?', [$from]);
                        }

                        if (filled($until)) {
                            $query->whereRaw($date.' <= ?', [$until]);
                        }
                    }),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(OrderStatus::cases())->mapWithKeys(
                        fn (OrderStatus $status): array => [$status->value => $status->getLabel() ?? $status->value],
                    )->all())
                    ->native(false),
                SelectFilter::make('product')
                    ->label('Product')
                    ->options(fn (): array => self::orderedProductOptions())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $productId = $data['value'] ?? null;

                        if (blank($productId)) {
                            return;
                        }

                        $query->whereHas(
                            'orderItems',
                            fn (Builder $items): Builder => $items->where('product_id', $productId),
                        );
                    }),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(3)
            ->deferFilters(false)
            ->recordUrl(fn (Order $record): ?string => $record->isCustomerEditable()
                ? static::getUrl('edit', ['record' => $record])
                : null)
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('downloadInvoice')
                    ->label(fn (Order $record): string => self::invoiceDownloadLabel($record))
                    ->tooltip('Download invoice')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn (Order $record): bool => $record->customerInvoice() instanceof Invoice)
                    ->url(fn (Order $record): string => route('customer-orders.invoice', $record)),
                Action::make('quick_view')
                    ->label('Details')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (Order $record): string => 'Order #'.$record->id.' items')
                    ->modalContent(fn (Order $record): Htmlable => new HtmlString(
                        view('filament.admin.components.order-items-quick-view', [
                            'order' => $record->loadMissing(['orderItems.product.color.collection', 'user']),
                        ])->render()
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalWidth('5xl'),
                Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-m-pencil-square')
                    ->visible(fn (Order $record): bool => $record->isCustomerEditable())
                    ->url(fn (Order $record): string => static::getUrl('edit', ['record' => $record])),
                Action::make('submitOrder')
                    ->label('Submit')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('success')
                    ->modalHeading('Submit order')
                    ->modalDescription('Review the package summary, add a comment if needed, then confirm. You can still edit the order for 2 hours after submit.')
                    ->modalSubmitActionLabel('Confirm')
                    ->schema([
                        View::make('filament.admin.components.customer-order-submit-summary')
                            ->viewData(function (Order $record): array {
                                $record->loadMissing('orderItems');

                                return AdminOrderResource::customerPackageCountsFromAmounts(
                                    $record->orderItems->pluck('amount', 'product_id')->all(),
                                    $record,
                                );
                            }),
                        Forms\Components\Textarea::make('warehouse_comment')
                            ->label('Comment')
                            ->rows(3)
                            ->maxLength(5000),
                    ])
                    ->fillForm(fn (Order $record): array => [
                        'warehouse_comment' => (string) ($record->warehouse_comment ?? ''),
                    ])
                    ->visible(fn (Order $record): bool => $record->status === OrderStatus::Draft)
                    ->action(function (Order $record, array $data): void {
                        $comment = trim((string) ($data['warehouse_comment'] ?? ''));
                        $record->update([
                            'warehouse_comment' => $comment !== '' ? $comment : null,
                        ]);

                        $result = app(\App\Services\ReservationService::class)->finalizeCustomerSubmission($record->fresh());

                        Notification::make()
                            ->title($result['order'] === null ? 'Reservation created' : 'Order submitted')
                            ->body($result['order'] === null
                                ? 'We will email you when the products are in stock.'
                                : ($result['reservation'] !== null
                                    ? 'In-stock items are pending. Upcoming items were saved as a reservation.'
                                    : 'Order #'.$record->id.' is pending. You can edit it for 2 hours.'))
                            ->success()
                            ->send();

                        if ($result['order'] === null && $result['reservation'] !== null) {
                            redirect(\App\Filament\Customer\Resources\Reservations\ReservationResource::getUrl('index'));
                        }
                    }),
            ])
            ->toolbarActions([]);
    }

    public static function getNavigationLabel(): string
    {
        return 'My orders ('.static::inProgressCount().')';
    }

    public static function inProgressCount(): int
    {
        $userId = auth()->id();

        if ($userId === null) {
            return 0;
        }

        return Order::query()
            ->where('user_id', $userId)
            ->whereIn('status', [
                OrderStatus::Pending,
                OrderStatus::Placed,
                OrderStatus::Approved,
                OrderStatus::Ordered,
                OrderStatus::Shipped,
            ])
            ->count();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('user_id', auth()->id())
            ->with([
                'user',
                'orderItems.product.color.collection',
                'invoices',
            ]);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->hasRole('customer') ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->hasRole('customer') ?? false;
    }

    public static function canEdit($record): bool
    {
        if (! (auth()->user()?->hasRole('customer') ?? false)) {
            return false;
        }

        return (int) $record->user_id === (int) auth()->id()
            && $record->isCustomerEditable();
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    private static function invoiceDownloadLabel(Order $record): string
    {
        $invoice = $record->customerInvoice();
        if ($invoice instanceof Invoice && filled($invoice->invoice_number)) {
            return trim((string) $invoice->invoice_number);
        }

        if (filled($record->customer_order_number)) {
            return trim((string) $record->customer_order_number);
        }

        return '#'.$record->getKey();
    }

    /**
     * @return array<int, string>
     */
    private static function orderedProductOptions(): array
    {
        $userId = auth()->id();

        if ($userId === null) {
            return [];
        }

        return Product::query()
            ->whereIn('id', OrderItem::query()
                ->whereIn('order_id', Order::query()->where('user_id', $userId)->select('id'))
                ->select('product_id'))
            ->orderBy('product_code')
            ->get(['id', 'product_code', 'name'])
            ->mapWithKeys(fn (Product $product): array => [
                (int) $product->id => filled($product->product_code)
                    ? (string) $product->product_code
                    : (string) $product->name,
            ])
            ->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'create' => Pages\CreateOrder::route('/create'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
