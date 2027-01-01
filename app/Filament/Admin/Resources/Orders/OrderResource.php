<?php

namespace App\Filament\Admin\Resources\Orders;

use App\Enums\OrderStatus;
use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Filament\Admin\Support\ProductLineItemCard;
use App\Models\Collection as CollectionModel;
use App\Models\Color;
use App\Models\Contact;
use App\Models\CustomerLevelPrice;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OriginCountry;
use App\Models\Package;
use App\Models\Product;
use App\Models\User;
use App\Services\FulfillmentOrderMailer;
use App\Services\OrderInvoiceCreator;
use App\Services\OrderPackageCalculator;
use App\Services\OrderShippedMailer;
use App\Services\OrderStockAllocator;
use App\Services\ReservationService;
use App\Services\UpcomingStock;
use App\Support\CustomerVisibleStock;
use App\Support\DateFormats;
use App\Support\Money;
use App\Support\SingleOptionField;
use App\Support\UploadLimits;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema as SchemaFacade;
use Illuminate\Support\HtmlString;
use UnitEnum;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Orders list';

    protected static ?string $modelLabel = 'Order';

    protected static ?string $pluralModelLabel = 'Orders';

    protected static string|UnitEnum|null $navigationGroup = 'Products and orders';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        $packageOptions = self::packageProfileOptions();

        return $schema
            ->columns(3)
            ->components([
                Select::make('status')
                    ->options(fn (Get $get, ?Order $record): array => self::statusOptionsForCustomer(
                        self::resolveCustomerForStatusOptions($get('user_id'), $record),
                        $record,
                    ))
                    ->required(fn (): bool => ! (auth()->user()?->hasRole('customer') ?? false))
                    ->native(false)
                    ->default(OrderStatus::Placed)
                    ->hidden(fn (): bool => auth()->user()?->hasRole('customer') ?? false),

                Select::make('user_id')
                    ->label('Customer')
                    ->relationship(
                        'user',
                        'name',
                        modifyQueryUsing: fn (Builder $query) => $query->role('customer'),
                    )
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => self::formatCustomerOptionLabel($record))
                    ->searchable()
                    ->preload()
                    ->live()
                    ->required(fn (): bool => ! (auth()->user()?->hasRole('customer') ?? false))
                    ->visible(fn (): bool => ! (auth()->user()?->hasRole('customer') ?? false)),

                Forms\Components\TextInput::make('shipping_cost')
                    ->numeric()
                    ->minValue(0)
                    ->default(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->label('Shipping cost')
                    ->readOnly(fn (): bool => self::isCustomerUser())
                    ->dehydrated(fn (): bool => ! self::isCustomerUser())
                    ->visible(fn (Get $get): bool => ! self::isCustomerUser() || (float) ($get('shipping_cost') ?? 0) > 0),

                Forms\Components\TextInput::make('tracking_number')
                    ->maxLength(255)
                    ->label('Tracking number')
                    ->visible(function (Get $get, ?Order $record): bool {
                        if (auth()->user()?->hasRole('customer') ?? false) {
                            return false;
                        }

                        $customer = self::resolveCustomerForStatusOptions($get('user_id'), $record);

                        return ! ($customer?->hasNoShipping() ?? false);
                    }),

                Forms\Components\TextInput::make('customer_order_number')
                    ->label('Customer order no.')
                    ->helperText(fn (): ?string => self::isCustomerUser()
                        ? null
                        : 'Optional — customer’s own system / PO number. Shown on the invoice when filled.')
                    ->maxLength(255)
                    ->nullable()
                    ->readOnly(fn (): bool => self::isCustomerUser())
                    ->dehydrated(fn (): bool => ! self::isCustomerUser())
                    ->visible(fn (Get $get): bool => ! self::isCustomerUser() || filled($get('customer_order_number'))),

                Forms\Components\Checkbox::make('customer_courier')
                    ->label('Customer will collect with own courier')
                    ->helperText('Mark this if the customer asked for their own courier in the comment. The shipping label can be uploaded now or later. DSV is emailed only after the label is on the order.')
                    ->live()
                    ->default(false)
                    ->visible(fn (Get $get, ?Order $record): bool => self::customerCourierFieldsVisible($get, $record))
                    ->dehydrated(fn (Get $get, ?Order $record): bool => self::customerCourierFieldsVisible($get, $record)),

                Forms\Components\FileUpload::make('attachment')
                    ->label('Attachment')
                    ->disk((string) config('filesystems.default', 'local'))
                    ->directory('order-courier-labels')
                    ->visibility('private')
                    ->acceptedFileTypes([
                        'application/pdf',
                        'image/jpeg',
                        'image/png',
                    ])
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->downloadable()
                    ->openable()
                    ->storeFileNamesIn('attachment_name')
                    ->visible(fn (Get $get, ?Order $record): bool => self::customerCourierFieldsVisible($get, $record) && (bool) $get('customer_courier'))
                    ->dehydrated(fn (Get $get, ?Order $record): bool => self::customerCourierFieldsVisible($get, $record) && (bool) $get('customer_courier'))
                    ->helperText(UploadLimits::withExistingNote('Optional now. Upload the courier shipping label (PDF, JPG, or PNG) when you have it.'))
                    ->columnSpanFull(),

                Forms\Components\Hidden::make('attachment_name'),

                DatePicker::make('order_date')
                    ->label('Date')
                    ->default(fn (): string => now()->toDateString())
                    ->dehydrated(fn (): bool => ! self::isCustomerUser())
                    ->visible(fn (): bool => SchemaFacade::hasColumn('orders', 'order_date') && ! self::isCustomerUser()),

                ...(($packageOptions !== [] && ! self::isCustomerUser())
                    ? [
                        SingleOptionField::make(
                            'package_id',
                            $packageOptions,
                            fn (Select $select): Select => $select
                                ->label('Package profile')
                                ->default(fn (): ?int => self::defaultPackageProfileId())
                                ->native(false)
                                ->searchable()
                                ->live(),
                        ),
                        Forms\Components\TextInput::make('pallet_count')
                            ->label('Pallets (manual override)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->helperText('Prefer editing in the Package box below (asks for confirmation). Empty = auto from rolls ÷ items on palette. Changing quantities clears a manual value. Max '.OrderPackageCalculator::MAX_ROLLS_PER_PALLET.' rolls/pallet.')
                            ->live(onBlur: true)
                            ->dehydrated(),
                    ]
                    : []),

                Forms\Components\Textarea::make('warehouse_comment')
                    ->label('Comment')
                    ->rows(3)
                    ->maxLength(5000)
                    ->helperText(fn (): ?string => self::isCustomerUser()
                        ? null
                        : 'One comment for the whole order. Included in the warehouse email.')
                    ->visible(fn (?Order $record): bool => ! self::isCustomerUser()
                        || $record?->status === OrderStatus::Pending)
                    ->dehydrated()
                    ->columnSpanFull(),

                View::make('filament.admin.components.order-package-summary')
                    ->viewData([
                        'packageProfiles' => self::packageProfiles(),
                        'initialPackageId' => self::defaultPackageProfileId(),
                        'productPackageIds' => self::productPackageIds(),
                        'resolvePackageFromProducts' => false,
                        'customerView' => false,
                    ])
                    ->columnSpanFull()
                    ->visible(fn (): bool => self::packageProfiles() !== [] && ! self::isCustomerUser()),

                View::make('filament.admin.components.order-line-section-totals')
                    ->columnSpanFull(),

                ...self::orderLineItemSections(),

                View::make('filament.admin.components.customer-order-package-counts')
                    ->viewData([
                        'packageProfiles' => self::packageProfiles(),
                        'initialPackageId' => self::defaultPackageProfileId(),
                        'productPackageIds' => self::productPackageIds(),
                    ])
                    ->columnSpanFull()
                    ->visible(fn (): bool => self::isCustomerUser()),
            ]);
    }

    /**
     * @return array<int, array<string, float|int|string>>
     */
    private static function packageProfiles(): array
    {
        return Package::query()
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Package $package): array => [
                (int) $package->id => [
                    'id' => (int) $package->id,
                    'name' => (string) $package->name,
                    'items_on_palette' => (int) ($package->items_on_palette ?? 0),
                    'total_weight' => (float) ($package->total_weight ?? 0),
                    'plastic_weight' => (float) ($package->plastic_weight ?? 0),
                    'cardboard_i_weight' => (float) ($package->cardboard_i_weight ?? 0),
                    'cardboard_ii_weight' => (float) ($package->cardboard_ii_weight ?? 0),
                    'palette_weight' => (float) ($package->palette_weight ?? 0),
                ],
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function packageProfileOptions(): array
    {
        return Package::query()
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Package $package): array => [
                (int) $package->id => sprintf(
                    '%s (palette: %s items)',
                    (string) $package->name,
                    (int) ($package->items_on_palette ?? 0),
                ),
            ])
            ->all();
    }

    private static function defaultPackageProfileId(): ?int
    {
        $id = Package::query()->orderBy('id')->value('id');

        return filled($id) ? (int) $id : null;
    }

    private static function isCustomerUser(): bool
    {
        return auth()->user()?->hasRole('customer') ?? false;
    }

    public static function customerCourierFieldsVisible(Get $get, ?Order $record): bool
    {
        if (self::isCustomerUser() || ! SchemaFacade::hasColumn('orders', 'customer_courier')) {
            return false;
        }

        $customer = self::resolveCustomerForStatusOptions($get('user_id'), $record);

        return ! ($customer instanceof User && $customer->hasNoShipping());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeCustomerCourierData(array $data): array
    {
        if (! SchemaFacade::hasColumn('orders', 'customer_courier')) {
            unset($data['customer_courier'], $data['attachment'], $data['attachment_name']);

            return $data;
        }

        $usesCourier = (bool) ($data['customer_courier'] ?? false);
        $data['customer_courier'] = $usesCourier;

        if (! $usesCourier) {
            $data['attachment'] = null;
            $data['attachment_name'] = null;

            return $data;
        }

        if (array_key_exists('attachment', $data)) {
            $data['attachment'] = Order::normalizeAttachmentPath($data['attachment']);
        }

        if (array_key_exists('attachment_name', $data) && is_array($data['attachment_name'])) {
            $name = reset($data['attachment_name']);
            $data['attachment_name'] = is_string($name) && trim($name) !== '' ? trim($name) : null;
        }

        return $data;
    }

    /**
     * @return array<int, int> product id => package id
     */
    private static function productPackageIds(): array
    {
        return Product::query()
            ->with(['color.collection.supplier:id,default_package_id'])
            ->get(['id', 'color_id'])
            ->mapWithKeys(function (Product $product): array {
                $packageId = $product->color?->collection?->supplier?->default_package_id;

                return filled($packageId) ? [(int) $product->id => (int) $packageId] : [];
            })
            ->all();
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     * @return array{packages: int, palletes: int, reserve: int}
     */
    public static function customerPackageCountsFromAmounts(array $amounts, ?Order $order = null): array
    {
        $split = app(ReservationService::class)->splitAmounts($amounts, $order);
        $packages = array_sum($split['order']);
        $reserve = array_sum($split['reservation']);

        if ($packages <= 0) {
            return [
                'packages' => 0,
                'palletes' => 0,
                'reserve' => $reserve,
            ];
        }

        $packageId = self::packageIdFromAmounts($split['order']);
        $package = filled($packageId) ? Package::query()->find($packageId) : null;
        $itemsOnPalette = OrderPackageCalculator::resolveItemsOnPalette($package);

        return [
            'packages' => $packages,
            'palletes' => max(1, (int) ceil($packages / max(1, $itemsOnPalette))),
            'reserve' => $reserve,
        ];
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     */
    public static function packageIdFromAmounts(array $amounts): ?int
    {
        $normalized = self::normalizeAmounts($amounts);

        if ($normalized === []) {
            return self::defaultPackageProfileId();
        }

        $products = Product::query()
            ->with(['color.collection.supplier:id,default_package_id'])
            ->whereIn('id', array_keys($normalized))
            ->get()
            ->keyBy('id');

        $votes = [];

        foreach ($normalized as $productId => $quantity) {
            $packageId = $products->get($productId)?->color?->collection?->supplier?->default_package_id;

            if (! filled($packageId)) {
                continue;
            }

            $votes[(int) $packageId] = ($votes[(int) $packageId] ?? 0) + $quantity;
        }

        if ($votes === []) {
            return self::defaultPackageProfileId();
        }

        arsort($votes);

        return (int) array_key_first($votes);
    }

    /**
     * Customer select: "Company name (First name Last name)" — space between name and surname, no comma.
     */
    public static function formatCustomerOptionLabel(User $record): string
    {
        $person = trim(implode(' ', array_filter([$record->name, $record->surname])));

        if (filled($record->company_name)) {
            return $person !== ''
                ? "{$record->company_name} ({$person})"
                : $record->company_name;
        }

        return $person !== '' ? $person : (string) ($record->name ?? $record->email ?? '');
    }

    /**
     * HTML for order line tooltip: collections as headings, one line per color with amount.
     */
    public static function buildOrderLinesTooltipHtml(Order $order): ?string
    {
        $order->loadMissing(['orderItems.product.productType', 'orderItems.product.color.collection']);

        if ($order->orderItems->isEmpty()) {
            return null;
        }

        $byCollection = $order->orderItems->groupBy(function ($item) {
            $product = $item->product;

            if ($product?->isCatalog()) {
                return $product->productType?->name ?? 'Catalog';
            }

            return $product?->color?->collection?->name ?? '—';
        })->sortKeys();

        $blocks = [];

        foreach ($byCollection as $collectionName => $lines) {
            $lines = $lines->sortBy(function ($item) {
                $product = $item->product;

                if ($product?->isCatalog()) {
                    return $product->name ?? $product->product_code ?? '';
                }

                return $product?->color?->color_code ?? '';
            });
            $safeCollection = htmlspecialchars((string) $collectionName, ENT_QUOTES, 'UTF-8');

            $rows = [];
            foreach ($lines as $item) {
                $product = $item->product;

                if ($product?->isCatalog()) {
                    $label = htmlspecialchars(
                        trim(($product->name ?? '—').' ('.($product->product_code ?? '—').')'),
                        ENT_QUOTES,
                        'UTF-8',
                    );
                } else {
                    $color = $product?->color;
                    $label = $color
                        ? htmlspecialchars($color->color_name.' ('.$color->color_code.')', ENT_QUOTES, 'UTF-8')
                    : '—';
                }

                $rows[] = '• '.$label.': '.(int) $item->amount;
            }

            $blocks[] = '<strong>'.$safeCollection.'</strong><br>'.implode('<br>', $rows);
        }

        return '<div class="fi-order-lines-tooltip">'.implode('<br><br>', $blocks).'</div>';
    }

    /**
     * @return array<int, Section>
     */
    private static function orderLineItemSections(): array
    {
        $groups = [];

        $viewer = auth()->user();
        $collections = CollectionModel::query()->orderBy('name');
        if ($viewer instanceof User && $viewer->hasRole(User::ROLE_CUSTOMER)) {
            $collections->visibleTo($viewer);
        }

        foreach (
            $collections
                ->with(['products' => fn ($query) => $query->with(['productType', 'color.collection'])->orderBy('color_id')])
                ->get() as $collection
        ) {
            $products = $collection->products
                ->sortBy(fn (Product $product): string => $product->color?->color_code ?? '')
                ->values();

            if ($products->isEmpty()) {
                continue;
            }

            $groups[] = self::makeOrderCatalogCollectionGroup(
                sectionKey: 'collection-'.$collection->id,
                heading: self::collectionSectionHeading($collection),
                cartCollectionName: (string) $collection->name,
                products: $products->all(),
                upcomingByProductId: self::upcomingCargoByProductIds($products->pluck('id')->all()),
                initiallyVisible: $groups === [],
            );
        }

        $catalogGroup = self::catalogOrderCatalogGroup(initiallyVisible: $groups === []);

        if ($catalogGroup !== null) {
            $groups[] = $catalogGroup;
        }

        return [
            Section::make()
                ->columnSpanFull()
                ->compact()
                ->extraAttributes([
                    'class' => 'fi-cargo-order-wrap fi-cargo-order-wrap--sales fi-cargo-order-wrap--grid'.(self::isCustomerUser() ? ' fi-cargo-order-wrap--customer' : ''),
                    'wire:ignore' => true,
                ])
                ->schema([
                    View::make('filament.admin.components.cargo-order-table-chrome')
                        ->viewData([
                            'headings' => ['', 'Color / product', 'Code', 'Stock', 'Upcoming', 'Amount'],
                            'showViewSwitch' => ! self::isCustomerUser(),
                        ])
                        ->columnSpanFull(),
                    ...$groups,
                ]),
        ];
    }

    private static function catalogColorLabel(Product $product): string
    {
        $color = $product->color;
        $name = trim((string) ($color !== null ? $color->color_name : ''));
        $code = trim((string) ($color !== null ? $color->color_code : ''));

        if ($name === '') {
            return $code !== '' ? $code : '—';
        }

        if ($code === '' || strcasecmp($name, $code) === 0) {
            return $name;
        }

        return $name.' ('.$code.')';
    }

    private static function catalogOrderCatalogGroup(bool $initiallyVisible = false): ?View
    {
        $products = Product::query()
            ->catalog()
            ->with('productType')
            ->orderBy('name')
            ->get();

        if ($products->isEmpty()) {
            return null;
        }

        $typeName = $products->first()?->productType?->name ?? 'Catalog';

        return self::makeOrderCatalogCollectionGroup(
            sectionKey: 'catalog',
            heading: $typeName,
            cartCollectionName: $typeName,
            products: $products->all(),
            upcomingByProductId: self::upcomingCargoByProductIds($products->pluck('id')->all()),
            initiallyVisible: $initiallyVisible,
        );
    }

    /**
     * @param  list<Product>  $products
     * @param  array<int, array{amount: int, estimated_arrival: string|null}>  $upcomingByProductId
     */
    private static function makeOrderCatalogCollectionGroup(
        string $sectionKey,
        string $heading,
        string $cartCollectionName,
        array $products,
        array $upcomingByProductId,
        bool $initiallyVisible = false,
    ): View {
        $colorStockMetersById = self::colorStockMetersByColorId($products);

        return View::make('filament.admin.components.order-catalog-collection')
            ->key('order-line-section-'.$sectionKey)
            ->columnSpanFull()
            ->viewData(function (?Order $record, Get $get) use ($sectionKey, $heading, $cartCollectionName, $products, $upcomingByProductId, $colorStockMetersById, $initiallyVisible): array {
                $amounts = is_array($get('order_amounts')) ? $get('order_amounts') : [];
                $visibleProducts = self::visibleOrderCatalogProducts(
                    $products,
                    $upcomingByProductId,
                    $record,
                    $amounts,
                );

                return [
                    'sectionKey' => $sectionKey,
                    'heading' => $heading,
                    'productIds' => array_values(array_map(
                        fn (Product $product): int => (int) $product->id,
                        $visibleProducts,
                    )),
                    'initiallyVisible' => $initiallyVisible,
                    'rows' => array_map(
                        fn (Product $product): array => self::orderCatalogRowData(
                            $product,
                            $heading,
                            self::isCustomerUser() ? $cartCollectionName : $heading,
                            $upcomingByProductId[$product->id] ?? null,
                            $record,
                            $amounts,
                            $colorStockMetersById,
                        ),
                        $visibleProducts,
                    ),
                ];
            });
    }

    /**
     * Same color with 25 m and 30 m: hide a size that cannot be ordered when the other size can.
     * If neither size can be ordered, keep the 30 m row as out of stock.
     *
     * @param  list<Product>  $products
     * @param  array<int, array{amount: int, estimated_arrival: string|null}>  $upcomingByProductId
     * @param  array<string|int, mixed>  $amounts
     * @return list<Product>
     */
    public static function visibleOrderCatalogProducts(
        array $products,
        array $upcomingByProductId,
        ?Order $record,
        array $amounts,
    ): array {
        $byColor = [];

        foreach ($products as $product) {
            $colorId = (int) ($product->color_id ?? 0);
            if ($product->isCatalog() || $colorId <= 0) {
                continue;
            }

            $byColor[$colorId][] = $product;
        }

        $hiddenIds = [];

        foreach ($byColor as $colorProducts) {
            $size25 = [];
            $size30 = [];

            foreach ($colorProducts as $product) {
                $size = $product->sizeMeters();
                if ($size === 25.0) {
                    $size25[] = $product;
                } elseif ($size === 30.0) {
                    $size30[] = $product;
                }
            }

            if ($size25 === [] || $size30 === []) {
                continue;
            }

            $has25 = self::catalogSizeCanBeOrdered($size25, $upcomingByProductId, $record, $amounts);
            $has30 = self::catalogSizeCanBeOrdered($size30, $upcomingByProductId, $record, $amounts);
            $keep25 = $has25;
            $keep30 = $has30 || ! $has25;

            foreach ($size25 as $product) {
                if (! $keep25 && ! self::catalogProductHasOrderedAmount($product, $amounts)) {
                    $hiddenIds[(int) $product->id] = true;
                }
            }

            foreach ($size30 as $product) {
                if (! $keep30 && ! self::catalogProductHasOrderedAmount($product, $amounts)) {
                    $hiddenIds[(int) $product->id] = true;
                }
            }
        }

        return array_values(array_filter(
            $products,
            fn (Product $product): bool => ! isset($hiddenIds[(int) $product->id]),
        ));
    }

    /**
     * @param  list<Product>  $products
     * @param  array<int, array{amount: int, estimated_arrival: string|null}>  $upcomingByProductId
     * @param  array<string|int, mixed>  $amounts
     */
    private static function catalogSizeCanBeOrdered(
        array $products,
        array $upcomingByProductId,
        ?Order $record,
        array $amounts,
    ): bool {
        foreach ($products as $product) {
            if (self::catalogProductHasOrderedAmount($product, $amounts)) {
                return true;
            }

            $upcoming = (int) ($upcomingByProductId[$product->id]['amount'] ?? 0);
            $reserved = self::reservedAmountOnOrder($record, (int) $product->id);

            if (self::availableOrderAmount($product, $upcoming, $reserved) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     */
    private static function catalogProductHasOrderedAmount(Product $product, array $amounts): bool
    {
        return (int) ($amounts[(string) $product->id] ?? $amounts[$product->id] ?? 0) > 0;
    }

    /**
     * Color-level stock meters (matches Reports → Low stock), keyed by color id.
     *
     * @param  list<Product>  $products
     * @return array<int, float>
     */
    public static function colorStockMetersByColorId(array $products): array
    {
        $colorIds = [];
        foreach ($products as $product) {
            if ($product->isCatalog()) {
                continue;
            }

            $colorId = (int) ($product->color_id ?? 0);
            if ($colorId > 0) {
                $colorIds[$colorId] = true;
            }
        }

        return Color::stockMetersByIds(array_keys($colorIds));
    }

    /**
     * @param  array{amount: int, estimated_arrival: string|null}|null  $upcoming
     * @param  array<string|int, mixed>  $amounts
     * @param  array<int, float>  $colorStockMetersById
     * @return array<string, mixed>
     */
    private static function orderCatalogRowData(
        Product $product,
        string $collectionName,
        string $cartCollectionName,
        ?array $upcoming,
        ?Order $record,
        array $amounts,
        array $colorStockMetersById = [],
    ): array {
        $search = strtolower(trim(implode(' ', array_filter([
            $collectionName,
            $product->color?->color_name,
            $product->color?->color_code,
            $product->product_code,
            $product->alternative_code,
            $product->oldSystemCode(),
            $product->name,
        ], fn ($value): bool => filled($value)))));

        $nameHtml = $product->isCatalog()
            ? '<div class="fi-cargo-order-name">'.e($product->name ?: '—').'</div>'
            : '<div class="fi-cargo-order-name">'.e(self::catalogColorLabel($product)).'</div>';

        $upcomingAmount = (int) ($upcoming['amount'] ?? 0);
        $estimatedArrival = filled($upcoming['estimated_arrival'] ?? null)
            ? DateFormats::arrival((string) $upcoming['estimated_arrival'])
            : null;

        $upcomingHtml = '<div class="fi-cargo-order-upcoming">—</div>';
        if ($upcoming !== null) {
            $date = $estimatedArrival !== null ? e($estimatedArrival) : '—';
            $upcomingLabel = self::isCustomerUser()
                ? CustomerVisibleStock::itemsLabel($upcomingAmount)
                : (string) $upcomingAmount;
            $upcomingHtml = self::isCustomerUser()
                ? '<div class="fi-cargo-order-upcoming fi-order-product-upcoming">'.$date.' '.e($upcomingLabel).'</div>'
                : '<div class="fi-cargo-order-upcoming fi-order-product-upcoming">'.e($upcomingLabel).' · Est. '.$date.'</div>';
        }

        $colorId = (int) ($product->color_id ?? 0);
        $recommended = (int) ($product->color?->recommended_stock ?? 0);
        $stockMeters = $product->stockMeters();
        $sizeMeters = $product->sizeMeters();
        // Recommended stock is per color — compare color totals, not each size SKU alone.
        $colorStockMeters = $colorId > 0
            ? (float) ($colorStockMetersById[$colorId] ?? $product->color?->stockMeters() ?? $stockMeters)
            : $stockMeters;
        $isLowStock = ! self::isCustomerUser()
            && ! $product->isCatalog()
            && $colorId > 0
            && $recommended > 0
            && $colorStockMeters < $recommended;

        $formatMeters = static function (float $meters): string {
            return rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.').'m';
        };

        $displayStockRolls = (int) $product->current_amount;
        $stockHtml = e((string) $displayStockRolls);
        if (self::isCustomerUser()) {
            if ($displayStockRolls <= 0) {
                $stockHtml = '<div class="fi-cargo-order-stock-label fi-cargo-order-stock-label--empty" title="Out of stock">Out of stock</div>';
            } else {
                $customerStockLabel = CustomerVisibleStock::itemsLabel($displayStockRolls);
                $stockHtml = '<div class="fi-cargo-order-stock-label" title="'.e($customerStockLabel).' in stock">'.e($customerStockLabel).'</div>';
            }
        } elseif (! $product->isCatalog() && $sizeMeters !== null) {
            $recommendedControl = $colorId > 0
                ? '<span class="fi-cargo-order-rec-btn is-disabled"'
                    .' data-recommended-stock="1"'
                    .' data-color-id="'.$colorId.'"'
                    .' data-recommended-value="'.$recommended.'"'
                    .' title="Recommended stock / low-stock benchmark (read-only)">'
                    .'<span data-rec-label>'.$recommended.'</span> m'
                    .'</span>'
                : '<span class="fi-cargo-order-rec-btn is-disabled">'.$recommended.' m</span>';

            $stockHtml = '<div class="fi-cargo-order-meta" title="'.e($formatMeters($stockMeters).' in stock').'">'
                .'<span class="fi-cargo-order-meta-formula">'
                .e($formatMeters($sizeMeters)).' × '.e((string) $displayStockRolls).' = '
                .'<strong class="fi-cargo-order-meta-total">'.e($formatMeters($stockMeters)).'</strong>'
                .'</span>'
                .'<span class="fi-cargo-order-meta-rec">('.$recommendedControl.')</span>'
                .'</div>';
        }

        $amount = (int) ($amounts[(string) $product->id] ?? $amounts[$product->id] ?? 0);
        $reservedOnOrder = self::reservedAmountOnOrder($record, (int) $product->id);
        $orderableStock = max(0, (int) $product->current_amount + $reservedOnOrder);
        $max = self::availableOrderAmount(
            $product,
            $upcomingAmount,
            $reservedOnOrder,
        );
        if (self::isCustomerUser()) {
            $max = CustomerVisibleStock::orderableItems($max);
            $amount = min($amount, $max);
        }

        $cartColorModel = $product->color;
        $cartColorCode = trim((string) ($cartColorModel !== null ? $cartColorModel->color_code : ''));
        $cartColorName = trim((string) ($cartColorModel !== null ? $cartColorModel->color_name : ($product->isCatalog() ? $product->name : '')));
        $cartColor = trim(implode(' ', array_filter([$cartColorCode, $cartColorName])));
        $cartSize = $product->sizeMeters();
        $cartLabel = trim(implode(' · ', array_filter([
            $cartCollectionName,
            $cartColor !== '' ? $cartColor : null,
            $cartSize ? $cartSize.' m' : null,
        ])));

        return [
            'product_id' => (int) $product->id,
            'cart_label' => $cartLabel,
            'cart_code' => (string) ($product->alternative_code ?: $product->product_code ?: $product->id),
            'search' => $search,
            // data-stock-meters drives JS low-stock class — must be color total.
            'stock_meters' => $colorStockMeters,
            'recommended' => self::isCustomerUser() ? 0 : $recommended,
            'color_id' => $colorId,
            'is_low_stock' => $isLowStock,
            'thumb_html' => ProductLineItemCard::thumbHtml($product),
            'name_html' => $nameHtml,
            'code_html' => '<div class="fi-cargo-order-code">'.e($product->oldSystemCode()).'</div>',
            'stock_html' => $stockHtml,
            'upcoming_html' => $upcomingHtml,
            'amount' => $amount,
            'max' => $max,
            'stock' => $orderableStock,
            'upcoming' => $upcomingAmount,
            'estimated_arrival' => $estimatedArrival,
            'unavailable_title' => $max <= 0
                ? self::unavailableOrderTitle($estimatedArrival)
                : null,
        ];
    }

    public static function unavailableOrderTitle(?string $estimatedArrival): string
    {
        if (filled($estimatedArrival)) {
            return self::isCustomerUser()
                ? 'Out of stock · '.$estimatedArrival
                : 'Out of stock · Est. '.$estimatedArrival;
        }

        return 'Out of stock';
    }

    /**
     * @param  array<int, int|string>  $productIds
     * @return array<int, array{amount: int, estimated_arrival: string|null}>
     */
    private static function upcomingCargoByProductIds(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }

        return UpcomingStock::byProductIds($ids);
    }

    private static function collectionSectionHeading(CollectionModel $collection): string
    {
        if (self::isCustomerUser()) {
            return (string) $collection->name;
        }

        $price = number_format(self::effectiveDisplayUnitPriceForCollection($collection), 2);

        return sprintf('%s — %s', $collection->name, Money::format((float) $price));
    }

    /**
     * Price labels in the form: customers see their level price per collection when set; otherwise collection default.
     * Other roles see the collection default price.
     */
    private static function effectiveDisplayUnitPriceForCollection(CollectionModel $collection): float
    {
        $user = auth()->user();
        if ($user?->hasRole('customer')) {
            return (float) self::unitPriceForCollection($collection, $user->customer_level_id);
        }

        return (float) $collection->price;
    }

    public static function reservedAmountOnOrder(?Order $order, int $productId): int
    {
        if ($order === null || ! $order->stock_reserved) {
            return 0;
        }

        $order->loadMissing('orderItems');

        foreach ($order->orderItems as $item) {
            if ((int) $item->product_id === $productId) {
                return (int) $item->amount;
            }
        }

        return 0;
    }

    public static function availableOrderAmount(Product $product, int $upcomingAmount = 0, int $reservedByThisOrder = 0): int
    {
        return max(0, (int) $product->current_amount + max(0, $reservedByThisOrder) + max(0, $upcomingAmount));
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     * @return array<int, int>
     */
    public static function clampAmountsToAvailability(array $amounts, bool $limitCustomerOrder = false): array
    {
        $normalized = self::normalizeAmounts($amounts);

        if ($normalized === []) {
            return [];
        }

        $productIds = array_keys($normalized);
        $stocks = Product::query()
            ->whereIn('id', $productIds)
            ->pluck('current_amount', 'id');
        $upcoming = self::upcomingCargoByProductIds($productIds);

        $clamped = [];

        foreach ($normalized as $productId => $amount) {
            $max = max(0, (int) ($stocks[$productId] ?? 0) + (int) ($upcoming[$productId]['amount'] ?? 0));
            if ($limitCustomerOrder) {
                $max = CustomerVisibleStock::orderableItems($max);
            }
            $amount = min($amount, $max);

            if ($amount > 0) {
                $clamped[$productId] = $amount;
            }
        }

        return $clamped;
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     */
    public static function syncOrderItemsFromAmounts(Order $order, array $amounts): void
    {
        $wasReserved = (bool) $order->stock_reserved;

        if ($wasReserved) {
            OrderStockAllocator::release($order);
        }

        $order->orderItems()->delete();

        foreach (self::clampAmountsToAvailability($amounts, CustomerVisibleStock::isCustomerViewer()) as $productId => $amount) {
            $order->orderItems()->create([
                'product_id' => $productId,
                'amount' => $amount,
            ]);
        }

        if ($wasReserved) {
            $order->unsetRelation('orderItems');
            OrderStockAllocator::reserve($order);
        }
    }

    public static function recalculateOrderAmount(Order $order): void
    {
        $order->loadMissing(['orderItems.product.productType', 'orderItems.product.color.collection', 'user.customerLevel']);
        $customerLevelId = $order->user?->customer_level_id;

        $total = 0.0;

        foreach ($order->orderItems as $item) {
            $product = $item->product;
            if ($product === null) {
                continue;
            }

            $amount = (int) $item->amount;

            if ($product->isCatalog()) {
                $total += self::catalogLineTotal($product->collectionUnitPrice(), $amount);

                continue;
            }

            $collection = $product->color?->collection;
            if ($collection === null) {
                continue;
            }

            $unit = (float) self::unitPriceForCollection($collection, $customerLevelId);
            $total += self::lineTotal($unit, $product->name, $amount);
        }

        $shipping = SchemaFacade::hasColumn('orders', 'shipping_cost')
            ? (float) $order->shipping_cost
            : 0.0;

        $order->update([
            'amount' => number_format($total + $shipping, 2, '.', ''),
        ]);
    }

    public static function lineTotal(float $unitPrice, mixed $size, int $quantity): float
    {
        return Product::lineTotalForSize($unitPrice, $size, $quantity);
    }

    public static function catalogLineTotal(float $unitPrice, int $quantity): float
    {
        return round($unitPrice * max(0, $quantity), 2);
    }

    public static function unitPriceForCollection(?CollectionModel $collection, ?int $customerLevelId): string
    {
        if ($collection === null) {
            return '0';
        }

        if ($customerLevelId !== null) {
            $override = CustomerLevelPrice::query()
                ->where('customer_level_id', $customerLevelId)
                ->where('collection_id', $collection->id)
                ->first();

            if ($override !== null) {
                return (string) $override->price;
            }
        }

        return (string) $collection->price;
    }

    /**
     * @return list<array{collection: string, color: string, product_code: string, size: string, amount: int, unit_price: float, line_total: float}>
     */
    public static function orderLineItemsSummary(Order $order): array
    {
        $order->loadMissing(['orderItems.product.productType', 'orderItems.product.color.collection', 'user']);
        $customerLevelId = $order->user?->customer_level_id;

        return $order->orderItems
            ->sortBy(fn ($item): array => [
                $item->product?->isCatalog()
                    ? ($item->product->productType?->name ?? 'Catalog')
                    : ($item->product?->color?->collection?->name ?? ''),
                $item->product?->isCatalog()
                    ? ($item->product->name ?? '')
                    : ($item->product?->color?->color_code ?? ''),
                $item->product?->product_code ?? '',
            ])
            ->map(function ($item) use ($customerLevelId): array {
                $product = $item->product;
                $amount = (int) $item->amount;

                if ($product?->isCatalog()) {
                    $unit = $product->collectionUnitPrice();

                    return [
                        'product_id' => (int) ($item->product_id ?? $product->id ?? 0),
                        'collection' => $product->productType?->name ?? 'Catalog',
                        'color' => $product->name ?? '—',
                        'product_code' => $product->alternative_code ?: ($product->product_code ?? '—'),
                        'size' => '—',
                        'amount' => $amount,
                        'unit_price' => $unit,
                        'line_total' => self::catalogLineTotal($unit, $amount),
                        'notes' => trim((string) ($item->notes ?? '')),
                    ];
                }

                $collection = $product?->color?->collection;
                $unit = $collection !== null
                    ? (float) self::unitPriceForCollection($collection, $customerLevelId)
                    : 0.0;
                $sizeLabel = $product?->name ?? '—';

                return [
                    'product_id' => (int) ($item->product_id ?? ($product !== null ? $product->id : 0)),
                    'collection' => $collection?->name ?? '—',
                    'color' => $product?->color
                        ? sprintf('%s (%s)', $product->color->color_name, $product->color->color_code)
                        : '—',
                    'product_code' => $product?->alternative_code ?: ($product?->product_code ?? '—'),
                    'size' => $sizeLabel,
                    'amount' => $amount,
                    'unit_price' => $unit,
                    'line_total' => self::lineTotal($unit, $product?->name, $amount),
                    'notes' => trim((string) ($item->notes ?? '')),
                ];
            })
            ->values()
            ->all();
    }

    public static function isOrderedStatus(mixed $status): bool
    {
        if ($status instanceof OrderStatus) {
            return $status === OrderStatus::Ordered;
        }

        return (string) $status === OrderStatus::Ordered->value;
    }

    public static function isTransitionToOrdered(mixed $newStatus, mixed $oldStatus): bool
    {
        return self::isOrderedStatus($newStatus) && ! self::isOrderedStatus($oldStatus);
    }

    public static function isShippedStatus(mixed $status): bool
    {
        if ($status instanceof OrderStatus) {
            return $status === OrderStatus::Shipped;
        }

        return (string) $status === OrderStatus::Shipped->value;
    }

    public static function isTransitionToShipped(mixed $newStatus, mixed $oldStatus): bool
    {
        return self::isShippedStatus($newStatus) && ! self::isShippedStatus($oldStatus);
    }

    public static function isCompletedStatus(mixed $status): bool
    {
        if ($status instanceof OrderStatus) {
            return $status === OrderStatus::Completed;
        }

        return (string) $status === OrderStatus::Completed->value;
    }

    public static function isTransitionToCompleted(mixed $newStatus, mixed $oldStatus): bool
    {
        return self::isCompletedStatus($newStatus) && ! self::isCompletedStatus($oldStatus);
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptionsForCustomer(?User $customer, ?Order $record = null): array
    {
        $skipShipped = $customer?->hasNoShipping() ?? false;
        $allowCancelled = (auth()->user()?->isAdmin() ?? false)
            || $record?->status === OrderStatus::Cancelled;

        $options = [];
        foreach (OrderStatus::cases() as $status) {
            if ($skipShipped && $status === OrderStatus::Shipped) {
                continue;
            }
            if ($status === OrderStatus::Cancelled && ! $allowCancelled) {
                continue;
            }
            $options[$status->value] = $status->getLabel() ?? $status->name;
        }

        return $options;
    }

    public static function adminCanCancelOrder(Order $order): bool
    {
        return (auth()->user()?->isAdmin() ?? false)
            && $order->status !== OrderStatus::Cancelled;
    }

    public static function cancelOrder(Order $order): void
    {
        $order->refresh();

        if (! self::adminCanCancelOrder($order)) {
            throw new \RuntimeException('Only an admin can cancel this order.');
        }

        $order->update(['status' => OrderStatus::Cancelled]);
    }

    public static function cancelOrderAction(): Action
    {
        return Action::make('cancelOrder')
            ->label('Cancel')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel order?')
            ->modalDescription('The order will be cancelled and any reserved quantities will be returned to stock.')
            ->modalSubmitActionLabel('Cancel order')
            ->visible(fn (?Order $record): bool => $record instanceof Order && self::adminCanCancelOrder($record))
            ->action(function (Order $record): void {
                try {
                    self::cancelOrder($record);
                } catch (\RuntimeException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->warning()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Order cancelled')
                    ->body('Reserved quantities were returned to stock.')
                    ->success()
                    ->send();
            });
    }

    public static function resolveCustomerForStatusOptions(mixed $userId, ?Order $record): ?User
    {
        if (filled($userId)) {
            $user = User::query()->find((int) $userId);

            return $user instanceof User ? $user : null;
        }

        $record?->loadMissing('user');

        return $record?->user instanceof User ? $record->user : null;
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     * @return array<int, int>
     */
    public static function normalizeAmounts(array $amounts): array
    {
        $normalized = [];

        foreach ($amounts as $productId => $amount) {
            $amount = (int) $amount;

            if ($amount > 0) {
                $normalized[(int) $productId] = $amount;
            }
        }

        return $normalized;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('#')
                    ->sortable(),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('user.company_name')
                        ->label('Customer')
                        ->searchable()
                        ->sortable()
                        ->placeholder('—'),
                    'customer_name',
                    fn (Order $record): bool => $record->user_id !== null,
                    title: 'Double-click to edit',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('order_date')
                        ->label('Order date')
                        ->date()
                        ->sortable()
                        ->placeholder('—'),
                    'order_date',
                ),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderStatus $state): string => $state->getLabel() ?? $state->name)
                    ->sortable()
                    ->action(
                        Action::make('changeStatus')
                            ->modalHeading('Change order status')
                            ->modalDescription(fn (Order $record): string => $record->skipsShipping()
                                ? 'No-shipping customer: mark Ordered with warehouse email, then mark Completed (creates invoice). Shipped is skipped.'
                                : 'When marking an order as Ordered or shipping it, you can review the email before sending it.')
                            ->schema([
                                Select::make('status')
                                    ->options(function (Order $record): array {
                                        $record->loadMissing('user');

                                        return self::statusOptionsForCustomer(
                                            $record->user instanceof User ? $record->user : null,
                                            $record,
                                        );
                                    })
                                    ->required()
                                    ->native(false)
                                    ->live()
                                    ->afterStateUpdated(function ($state, Set $set, Order $record): void {
                                        if (self::isTransitionToOrdered($state, $record->status)) {
                                            $record->loadMissing('user');
                                            $customer = $record->user instanceof User ? $record->user : null;
                                            $set('email_subject', FulfillmentOrderMailer::defaultSubject((int) $record->getKey(), $customer));
                                            $set('email_body', FulfillmentOrderMailer::preview($record));

                                            return;
                                        }

                                        if (self::isTransitionToShipped($state, $record->status) && ! $record->skipsShipping()) {
                                            $set('tracking_number', $record->tracking_number ?? '');
                                            $set('email_subject', null);
                                            $set('email_body', OrderShippedMailer::preview($record, $record->tracking_number));

                                            return;
                                        }

                                        $set('email_subject', null);
                                        $set('email_body', null);
                                    }),

                                Forms\Components\TextInput::make('tracking_number')
                                    ->label('Tracking number')
                                    ->maxLength(255)
                                    ->visible(fn (Get $get, Order $record): bool => self::isShippedStatus($get('status'))
                                        && ! $record->skipsShipping())
                                    ->required(fn (Get $get, Order $record): bool => self::isShippedStatus($get('status'))
                                        && ! $record->skipsShipping())
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, Set $set, Order $record, Get $get): void {
                                        if ($record->skipsShipping() || ! self::isTransitionToShipped($get('status'), $record->status)) {
                                            return;
                                        }

                                        $set('email_body', OrderShippedMailer::preview($record, is_string($state) ? $state : null));
                                    }),

                                Forms\Components\TextInput::make('email_subject')
                                    ->label('Subject')
                                    ->helperText('Template subject + company name + order id (editable).')
                                    ->maxLength(500)
                                    ->columnSpanFull()
                                    ->visible(fn (Get $get, Order $record): bool => self::isTransitionToOrdered($get('status'), $record->status)),

                                Forms\Components\Textarea::make('email_body')
                                    ->label('Email preview')
                                    ->rows(14)
                                    ->extraInputAttributes([
                                        'style' => 'font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; white-space: pre;',
                                    ])
                                    ->columnSpanFull()
                                    ->visible(fn (Get $get, Order $record): bool => self::isTransitionToOrdered($get('status'), $record->status)
                                        || (self::isTransitionToShipped($get('status'), $record->status) && ! $record->skipsShipping())),
                            ])
                            ->fillForm(fn (Order $record): array => [
                                'status' => $record->status->value,
                                'tracking_number' => $record->tracking_number ?? '',
                                'email_subject' => '',
                                'email_body' => '',
                            ])
                            ->modalSubmitActionLabel('Confirm')
                            ->extraModalFooterActions(fn (Action $action): array => [
                                $action->makeModalSubmitAction('confirmAndSendEmail', arguments: ['sendEmail' => true])
                                    ->label('Confirm and send email')
                                    ->color('success'),
                            ])
                            ->action(function (Order $record, array $data, array $arguments): void {
                                $newStatus = $data['status'] instanceof OrderStatus
                                    ? $data['status']
                                    : OrderStatus::from($data['status']);
                                $oldStatus = $record->status;

                                if ($newStatus === OrderStatus::Cancelled && ! (auth()->user()?->isAdmin() ?? false)) {
                                    Notification::make()
                                        ->title('Only an admin can cancel an order')
                                        ->warning()
                                        ->send();

                                    return;
                                }
                                $shouldSendEmail = (bool) ($arguments['sendEmail'] ?? false);
                                $skipsShipping = $record->skipsShipping();

                                if ($skipsShipping && $newStatus === OrderStatus::Shipped) {
                                    Notification::make()
                                        ->title('Shipped is not used for no-shipping customers')
                                        ->body('Use Completed instead — invoice is created on that step.')
                                        ->warning()
                                        ->send();

                                    return;
                                }

                                $update = [
                                    'status' => $newStatus,
                                ];

                                if (self::isShippedStatus($newStatus) && ! $skipsShipping) {
                                    $update['tracking_number'] = filled($data['tracking_number'] ?? null)
                                        ? $data['tracking_number']
                                        : null;
                                }

                                $record->update($update);

                                $shouldCreateInvoice = (! $skipsShipping && self::isTransitionToShipped($newStatus, $oldStatus))
                                    || ($skipsShipping && self::isTransitionToCompleted($newStatus, $oldStatus));

                                if ($shouldCreateInvoice) {
                                    try {
                                        OrderInvoiceCreator::createFromShippedOrder($record->fresh(['user']));
                                    } catch (\Throwable $exception) {
                                        Notification::make()
                                            ->title('Status updated, but invoice was not created')
                                            ->body($exception->getMessage())
                                            ->warning()
                                            ->send();
                                    }
                                }

                                if (! $shouldSendEmail) {
                                    return;
                                }

                                if (self::isTransitionToOrdered($newStatus, $oldStatus)) {
                                    try {
                                        FulfillmentOrderMailer::send(
                                            $record->fresh(['orderItems.product.color.collection', 'user']),
                                            $data['email_body'] ?? null,
                                            [],
                                            null,
                                            null,
                                            filled($data['email_subject'] ?? null) ? trim((string) $data['email_subject']) : null,
                                        );

                                        Notification::make()
                                            ->title('Email sent to fulfillment warehouse')
                                            ->success()
                                            ->send();
                                    } catch (\Throwable $exception) {
                                        Notification::make()
                                            ->title('Status updated, but email was not sent')
                                            ->body($exception->getMessage())
                                            ->warning()
                                            ->send();
                                    }

                                    return;
                                }

                                if (self::isTransitionToShipped($newStatus, $oldStatus) && ! $skipsShipping) {
                                    try {
                                        OrderShippedMailer::send(
                                            $record->fresh(['user']),
                                            $data['tracking_number'] ?? null,
                                            $data['email_body'] ?? null,
                                        );

                                        Notification::make()
                                            ->title('Email sent to customer')
                                            ->success()
                                            ->send();
                                    } catch (\Throwable $exception) {
                                        Notification::make()
                                            ->title('Status updated, but email was not sent')
                                            ->body($exception->getMessage())
                                            ->warning()
                                            ->send();
                                    }
                                }
                            }),
                    ),

                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Payment status')
                    ->badge()
                    ->getStateUsing(fn (Order $record): string => $record->paymentSettlementLabel())
                    ->color(fn (Order $record): string => $record->paymentSettlementColor())
                    ->tooltip(function (Order $record): ?string {
                        $invoices = $record->invoiceCollection();
                        if ($invoices->isEmpty()) {
                            return 'No invoice linked to this order';
                        }

                        return $invoices
                            ->map(fn ($invoice): string => trim((string) ($invoice->invoice_number ?: '#'.$invoice->id))
                                .' · '.$invoice->paymentSettlementLabel())
                            ->implode("\n");
                    })
                    ->action(
                        Action::make('changePaymentStatus')
                            ->modalHeading('Change payment status')
                            ->modalDescription(fn (Order $record): string => $record->invoiceCollection()->isEmpty()
                                ? 'This order has no linked invoice yet.'
                                : 'Updates paid amount on linked invoice(s).')
                            ->disabled(fn (Order $record): bool => $record->invoiceCollection()->isEmpty())
                            ->schema([
                                Select::make('payment_status')
                                    ->label('Payment status')
                                    ->options([
                                        'paid' => 'Paid',
                                        'partly_paid' => 'Partly paid',
                                        'unpaid' => 'Not paid',
                                    ])
                                    ->required()
                                    ->native(false)
                                    ->live(),

                                Forms\Components\TextInput::make('paid_amount')
                                    ->label('Paid amount')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->prefix(Money::prefix())
                                    ->required(fn (Get $get): bool => $get('payment_status') === 'partly_paid')
                                    ->visible(fn (Get $get): bool => $get('payment_status') === 'partly_paid')
                                    ->helperText(fn (Order $record): string => 'Invoice total: '
                                        .Money::format($record->invoiceCollection()->sum(fn (Invoice $invoice): float => (float) $invoice->sum_inc_vat))),
                            ])
                            ->fillForm(function (Order $record): array {
                                $status = $record->paymentSettlementStatus() ?? 'unpaid';
                                $paid = round($record->invoiceCollection()->sum(
                                    fn (Invoice $invoice): float => (float) ($invoice->paid_amount ?? 0),
                                ), 2);

                                return [
                                    'payment_status' => $status,
                                    'paid_amount' => $paid,
                                ];
                            })
                            ->modalSubmitActionLabel('Confirm')
                            ->action(function (Order $record, array $data): void {
                                $invoices = $record->invoiceCollection();
                                if ($invoices->isEmpty()) {
                                    Notification::make()
                                        ->title('No invoice linked')
                                        ->body('Create or link an invoice before changing payment status.')
                                        ->warning()
                                        ->send();

                                    return;
                                }

                                $status = (string) ($data['payment_status'] ?? 'unpaid');

                                if ($status === 'paid') {
                                    foreach ($invoices as $invoice) {
                                        $invoice->markFullyPaid();
                                    }

                                    Notification::make()
                                        ->title('Marked as paid')
                                        ->success()
                                        ->send();

                                    return;
                                }

                                if ($status === 'unpaid') {
                                    foreach ($invoices as $invoice) {
                                        $invoice->markUnpaid();
                                    }

                                    Notification::make()
                                        ->title('Marked as not paid')
                                        ->success()
                                        ->send();

                                    return;
                                }

                                $paidAmount = max(0, round((float) ($data['paid_amount'] ?? 0), 2));
                                $remaining = $paidAmount;

                                foreach ($invoices as $invoice) {
                                    $total = round((float) ($invoice->sum_inc_vat ?? 0), 2);
                                    $allocate = min($total, $remaining);

                                    $invoice->forceFill([
                                        'paid_amount' => $allocate,
                                        'paid' => false,
                                    ]);
                                    $invoice->normalizePaymentState();
                                    $invoice->save();

                                    $remaining = max(0, round($remaining - $allocate, 2));
                                }

                                Notification::make()
                                    ->title('Payment status updated')
                                    ->body('Paid amount set to '.Money::format($paidAmount).'.')
                                    ->success()
                                    ->send();
                            }),
                    ),

                Tables\Columns\TextColumn::make('invoices')
                    ->label('Invoice')
                    ->getStateUsing(function (Order $record): HtmlString|string {
                        $invoices = $record->invoiceCollection();
                        if ($invoices->isEmpty()) {
                            return '—';
                        }

                        $links = $invoices
                            ->map(fn ($invoice): string => $invoice->openDocumentLinksHtml())
                            ->all();

                        return new HtmlString(implode('<br>', $links));
                    })
                    ->html()
                    ->placeholder('—')
                    ->toggleable(),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('shipping_cost')
                        ->label('Shipping')
                        ->formatStateUsing(fn (mixed $state): string => Money::format($state))
                        ->alignEnd()
                        ->sortable(),
                    'shipping_cost',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('tracking_number')
                        ->label('Tracking')
                        ->placeholder('—')
                        ->sortable(),
                    'tracking_number',
                ),

                Tables\Columns\IconColumn::make('customer_courier')
                    ->label('Own courier')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('customer_order_number')
                    ->label('Customer order no.')
                    ->placeholder('—')
                    ->toggleable()
                    ->searchable()
                    ->wrap(),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Total amount')
                    ->formatStateUsing(fn ($state): string => Money::format($state))
                    ->tooltip(function (Order $record): ?HtmlString {
                        $html = self::buildOrderLinesTooltipHtml($record);

                        return $html !== null ? new HtmlString($html) : null;
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('user.name')
                    ->label('Customer name')
                    ->searchable()
                    ->sortable()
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
                SelectFilter::make('user_id')
                    ->label('Customer')
                    ->relationship(
                        'user',
                        'company_name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query
                            ->whereHas(
                                'roles',
                                fn (Builder $roles): Builder => $roles->where('name', User::ROLE_CUSTOMER),
                            )
                            ->orderBy('company_name'),
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (User $record): string => self::formatCustomerOptionLabel($record),
                    )
                    ->searchable()
                    ->preload()
                    ->native(false),

                SelectFilter::make('contact_id')
                    ->label('Invoice contact')
                    ->options(fn (): array => Contact::query()->orderBy('company_name')->pluck('company_name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if (blank($value)) {
                            return;
                        }

                        $query->whereHas(
                            'invoices',
                            fn (Builder $invoiceQuery) => $invoiceQuery->where('contact_id', $value),
                        );
                    }),

                SelectFilter::make('customer_market')
                    ->label('Market')
                    ->options([
                        'lithuania' => 'Lithuania',
                        'export' => 'Export',
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if ($value === 'lithuania') {
                            $query->whereHas('user', fn (Builder $user) => $user->lithuaniaMarket());

                            return;
                        }

                        if ($value === 'export') {
                            $query->whereHas('user', fn (Builder $user) => $user->exportMarket());
                        }
                    }),

                SelectFilter::make('customer_country')
                    ->label('Country')
                    ->options(fn (): array => OriginCountry::options())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;

                        if (blank($value)) {
                            return;
                        }

                        $country = trim((string) $value);

                        $query->where(function (Builder $builder) use ($country): void {
                            $builder
                                ->whereHas('user', function (Builder $user) use ($country): void {
                                    $user->whereRaw('LOWER(TRIM(company_country)) = ?', [mb_strtolower($country)]);
                                })
                                ->orWhereHas('invoices.contact', function (Builder $contact) use ($country): void {
                                    $contact->whereRaw('LOWER(TRIM(company_country)) = ?', [mb_strtolower($country)]);
                                });
                        });
                    }),

                SelectFilter::make('payment_status')
                    ->label('Payment')
                    ->options([
                        'paid' => 'Paid',
                        'partly_paid' => 'Partly paid',
                        'unpaid' => 'Not paid',
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if (blank($value)) {
                            return;
                        }

                        $fullyPaid = function (Builder $invoiceQuery): void {
                            $invoiceQuery->where(function (Builder $builder): void {
                                $builder
                                    ->where('paid', true)
                                    ->orWhereRaw('COALESCE(sum_inc_vat, 0) > 0.004 AND ABS(COALESCE(paid_amount, 0) - sum_inc_vat) < 0.005');
                            });
                        };

                        $query->whereHas('invoices', function (Builder $invoiceQuery) use ($value, $fullyPaid): void {
                            if ($value === 'paid') {
                                $fullyPaid($invoiceQuery);

                                return;
                            }

                            if ($value === 'partly_paid') {
                                $invoiceQuery
                                    ->whereRaw('COALESCE(paid_amount, 0) > 0.004')
                                    ->where(function (Builder $builder) use ($fullyPaid): void {
                                        $builder->whereNot(fn (Builder $inner) => $fullyPaid($inner));
                                    });

                                return;
                            }

                            if ($value === 'unpaid') {
                                $invoiceQuery
                                    ->whereRaw('COALESCE(paid_amount, 0) <= 0.004')
                                    ->where(function (Builder $builder) use ($fullyPaid): void {
                                        $builder->whereNot(fn (Builder $inner) => $fullyPaid($inner));
                                    });
                            }
                        });
                    }),

                SelectFilter::make('month')
                    ->label('Month')
                    ->placeholder('All months')
                    ->options(fn (): array => self::orderMonthFilterOptions())
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = trim((string) ($data['value'] ?? ''));
                        if ($value === '' || $value === 'any') {
                            return;
                        }

                        if (preg_match('/^\d{4}-\d{2}$/', $value) !== 1) {
                            return;
                        }

                        [$year, $month] = array_map('intval', explode('-', $value));
                        $start = Carbon::create($year, $month, 1)->startOfDay();
                        $end = $start->copy()->endOfMonth();

                        $query->whereRaw(
                            'COALESCE(DATE(order_date), DATE(created_at)) BETWEEN ? AND ?',
                            [$start->toDateString(), $end->toDateString()],
                        );
                    }),

                Filter::make('invoice_dates')
                    ->label('Invoice dates')
                    ->schema([
                        DatePicker::make('from')
                            ->label('From')
                            ->native(false),
                        DatePicker::make('until')
                            ->label('Until')
                            ->native(false),
                    ])
                    ->columns(2)
                    ->columnSpan(2)
                    ->query(function (Builder $query, array $data): void {
                        if (filled($data['from'] ?? null)) {
                            $query->whereHas(
                                'invoices',
                                fn (Builder $invoiceQuery) => $invoiceQuery->whereDate('invoice_date', '>=', $data['from']),
                            );
                        }

                        if (filled($data['until'] ?? null)) {
                            $query->whereHas(
                                'invoices',
                                fn (Builder $invoiceQuery) => $invoiceQuery->whereDate('invoice_date', '<=', $data['until']),
                            );
                        }
                    }),

                Filter::make('finance')
                    ->label('Type / category')
                    ->schema([
                        Select::make('finance_kind')
                            ->label('Type')
                            ->options([
                                'income' => 'Income',
                                'expense' => 'Expense',
                                Invoice::OWN_ACCOUNT_FILTER => Invoice::OWN_ACCOUNT_LABEL,
                                'missing' => 'Missing type',
                            ])
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                                if ($state === 'missing') {
                                    $set('finance_type', null);

                                    return;
                                }

                                if ($state === Invoice::OWN_ACCOUNT_FILTER) {
                                    $set('finance_type', Invoice::OWN_ACCOUNT_FILTER);

                                    return;
                                }

                                $type = $get('finance_type');
                                if (! filled($type) || $state === null) {
                                    return;
                                }

                                if ($type === Invoice::OWN_ACCOUNT_FILTER) {
                                    $set('finance_type', null);

                                    return;
                                }

                                $prefix = str_starts_with((string) $type, 'income:') ? 'income' : 'expense';
                                if ($state !== $prefix) {
                                    $set('finance_type', null);
                                }
                            }),

                        Select::make('finance_type')
                            ->label('Category')
                            ->options(fn (): array => Invoice::financeCategorySelectOptions())
                            ->searchable()
                            ->preload()
                            ->placeholder('All')
                            ->native(false)
                            ->live()
                            ->visible(fn (Get $get): bool => ($get('finance_kind') ?? null) !== 'missing')
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                if (! filled($state)) {
                                    return;
                                }

                                if ($state === Invoice::OWN_ACCOUNT_FILTER) {
                                    $set('finance_kind', Invoice::OWN_ACCOUNT_FILTER);

                                    return;
                                }

                                $set(
                                    'finance_kind',
                                    str_starts_with($state, 'income:') ? 'income' : 'expense',
                                );
                            }),
                    ])
                    ->columns(2)
                    ->columnSpan(2)
                    ->query(function (Builder $query, array $data): void {
                        $financeKind = $data['finance_kind'] ?? null;
                        $financeType = $data['finance_type'] ?? null;

                        if (blank($financeKind) && blank($financeType)) {
                            return;
                        }

                        $query->whereHas('invoices', function (Builder $invoiceQuery) use ($financeKind, $financeType): void {
                            self::applyInvoiceFinanceFilter($invoiceQuery, $financeKind, $financeType);
                        });
                    }),

                SelectFilter::make('private_provider')
                    ->label('Private provider')
                    ->options([
                        '1' => 'Yes',
                        '0' => 'No',
                    ])
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if ($value === null || $value === '') {
                            return;
                        }

                        $query->whereHas(
                            'invoices',
                            fn (Builder $invoiceQuery) => $invoiceQuery->where('private_provider', (bool) (int) $value),
                        );
                    }),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(4)
            ->deferFilters(false)
            ->defaultSort(
                SchemaFacade::hasColumn('orders', 'order_date') ? 'order_date' : 'id',
                'desc',
            )
            ->recordActions([
                Action::make('quick_view')
                    ->label('Quick view')
                    ->icon('heroicon-o-eye')
                    ->iconButton()
                    ->tooltip('Quick view')
                    ->modalHeading(fn (Order $record): string => 'Order #'.$record->id.' items')
                    ->modalContent(fn (Order $record): Htmlable => new HtmlString(
                        view('filament.admin.components.order-items-quick-view', [
                            'order' => $record->loadMissing(['orderItems.product.color.collection', 'user']),
                        ])->render()
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalWidth('5xl'),
                Action::make('regenerateInvoice')
                    ->label('Regenerate invoice')
                    ->icon('heroicon-o-arrow-path')
                    ->iconButton()
                    ->tooltip('Regenerate invoice')
                    ->color('gray')
                    ->visible(fn (Order $record): bool => $record->invoiceCollection()->isNotEmpty())
                    ->action(function (Order $record): void {
                        try {
                            $synced = OrderInvoiceCreator::syncExistingForOrder($record->load('invoices'));

                            Notification::make()
                                ->title('Invoice PDF regenerated on SharePoint')
                                ->body(count($synced) === 1
                                    ? 'Linked sales invoice was updated.'
                                    : count($synced).' linked sales invoices were updated.')
                                ->success()
                                ->send();
                        } catch (\Throwable $exception) {
                            Notification::make()
                                ->title('Invoice PDF could not be regenerated')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('openInvoiceSharepoint')
                    ->label('Open invoice')
                    ->icon('heroicon-o-document-text')
                    ->iconButton()
                    ->tooltip('Open invoice on SharePoint')
                    ->url(fn (Order $record): ?string => $record->invoiceCollection()
                        ->map(fn (Invoice $invoice): ?string => $invoice->primarySharepointUrl())
                        ->first(fn (?string $url): bool => filled($url)))
                    ->openUrlInNewTab()
                    ->visible(fn (Order $record): bool => $record->invoiceCollection()->contains(
                        fn (Invoice $invoice): bool => filled($invoice->primarySharepointUrl()),
                    )),
                self::cancelOrderAction()
                    ->iconButton()
                    ->tooltip('Cancel order'),
                EditAction::make()
                    ->iconButton()
                    ->tooltip('Edit'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private static function orderMonthFilterOptions(): array
    {
        $connection = Order::query()->getConnection();
        $monthExpression = $connection->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', COALESCE(order_date, created_at))"
            : "DATE_FORMAT(COALESCE(order_date, created_at), '%Y-%m')";

        $keys = Order::query()
            ->selectRaw("{$monthExpression} as month_key")
            ->groupBy('month_key')
            ->orderByDesc('month_key')
            ->pluck('month_key')
            ->filter(fn ($key): bool => is_string($key) && preg_match('/^\d{4}-\d{2}$/', $key) === 1)
            ->values()
            ->all();

        if ($keys === []) {
            $keys = [now()->format('Y-m')];
        }

        $options = [];
        foreach ($keys as $key) {
            $options[(string) $key] = Carbon::createFromFormat('Y-m', (string) $key)->format('Y F');
        }

        return $options;
    }

    private static function applyInvoiceFinanceFilter(Builder $invoiceQuery, mixed $financeKind, mixed $financeType): void
    {
        if (filled($financeType) && is_string($financeType)) {
            if ($financeType === Invoice::OWN_ACCOUNT_FILTER) {
                $invoiceQuery->where('is_own_account', true);

                return;
            }

            if (str_starts_with($financeType, 'income:')) {
                $invoiceQuery->where('income_type_id', (int) substr($financeType, strlen('income:')))
                    ->where('is_own_account', false);

                return;
            }

            if (str_starts_with($financeType, 'expense:')) {
                $invoiceQuery->where('expense_type_id', (int) substr($financeType, strlen('expense:')))
                    ->where('is_own_account', false);

                return;
            }
        }

        if ($financeKind === 'income') {
            $invoiceQuery->whereNotNull('income_type_id')->where('is_own_account', false);

            return;
        }

        if ($financeKind === 'expense') {
            $invoiceQuery->whereNotNull('expense_type_id')->where('is_own_account', false);

            return;
        }

        if ($financeKind === Invoice::OWN_ACCOUNT_FILTER) {
            $invoiceQuery->where('is_own_account', true);

            return;
        }

        if ($financeKind === 'missing') {
            $invoiceQuery
                ->where('is_own_account', false)
                ->whereNull('income_type_id')
                ->whereNull('expense_type_id');
        }
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'user',
            'orderItems.product.color.collection',
            'invoices',
        ]);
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
            'index' => Pages\ListOrders::route('/'),
            'create' => Pages\CreateOrder::route('/create'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }
}
