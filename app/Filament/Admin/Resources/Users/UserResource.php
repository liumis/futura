<?php

namespace App\Filament\Admin\Resources\Users;

use App\Enums\AdminModule;
use App\Enums\InvoiceLanguage;
use App\Enums\NotificationType;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Models\Collection;
use App\Models\CustomerLevel;
use App\Models\Invoice;
use App\Models\OriginCountry;
use App\Models\User;
use App\Models\VatRate;
use App\Rules\UniqueUserEmail;
use App\Services\AdminHomepage;
use App\Services\Impersonation;
use App\Services\VatRateResolver;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use RuntimeException;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Users';

    protected static ?string $modelLabel = 'User';

    protected static ?string $pluralModelLabel = 'Users';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema, bool $customersOnly = false): Schema
    {
        $isCustomerContext = static fn (callable $get): bool => $customersOnly
            || User::formStateIncludesCustomerRole(is_array($get('roles')) ? $get('roles') : null);

        return $schema
            ->components([
                Forms\Components\TextInput::make('name')
                    ->label('First name')
                    ->required(fn (callable $get, ?User $record): bool => self::personNameRequired($customersOnly, $get, $record))
                    ->helperText(fn (callable $get, ?User $record): ?string => self::personNameRequired($customersOnly, $get, $record)
                        ? null
                        : 'Optional. Leave blank when the customer has no contact person.')
                    ->maxLength(255),

                Forms\Components\TextInput::make('surname')
                    ->label('Surname')
                    ->required(fn (callable $get, ?User $record): bool => self::personNameRequired($customersOnly, $get, $record))
                    ->helperText(fn (callable $get, ?User $record): ?string => self::personNameRequired($customersOnly, $get, $record)
                        ? null
                        : 'Optional. Leave blank when the customer has no contact person.')
                    ->maxLength(255),

                Forms\Components\TextInput::make('email')
                    ->email()
                    ->required()
                    ->live(onBlur: true)
                    ->rule(fn (?User $record): UniqueUserEmail => new UniqueUserEmail($record?->getKey()))
                    ->maxLength(255),

                Forms\Components\Toggle::make('is_active')
                    ->label('Active')
                    ->helperText('Inactive users cannot log in. Use this for former staff or customers.')
                    ->default(true)
                    ->required()
                    ->inline(false)
                    ->disabled(fn (?User $record): bool => $record?->isLastAdmin() && $record->isActive())
                    ->dehydrated(),

                Forms\Components\TextInput::make('phone')
                    ->tel()
                    ->maxLength(50)
                    ->label('Phone'),

                Forms\Components\TextInput::make('password')
                    ->password()
                    ->revealable()
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->maxLength(255)
                    ->label('Password')
                    ->helperText(fn (string $operation): ?string => $operation === 'edit'
                        ? 'Leave blank to keep the current password.'
                        : null),

                Forms\Components\Placeholder::make('password_changed_at_display')
                    ->label('Password set')
                    ->content(fn (?User $record): string => $record instanceof User
                        ? $record->displayDateTime($record->password_changed_at)
                        : '—')
                    ->visible(fn (string $operation): bool => $operation === 'edit'),

                Forms\Components\Placeholder::make('last_login_at_display')
                    ->label('Last login')
                    ->content(fn (?User $record): string => $record instanceof User
                        ? $record->displayDateTime($record->last_login_at)
                        : '—')
                    ->visible(fn (string $operation): bool => $operation === 'edit'),

                Forms\Components\Select::make('roles')
                    ->relationship(
                        'roles',
                        'name',
                        function (Builder $query): Builder {
                            $names = auth()->user()?->assignableRoleNames() ?? [];

                            return $query
                                ->where('guard_name', 'web')
                                ->when(
                                    $names === [],
                                    fn (Builder $q): Builder => $q->whereRaw('0 = 1'),
                                    fn (Builder $q): Builder => $q->whereIn('name', $names),
                                );
                        },
                    )
                    ->multiple()
                    ->preload()
                    ->searchable()
                    ->required()
                    ->live()
                    ->label('Roles')
                    ->visible(! $customersOnly)
                    ->dehydrated(! $customersOnly),

                Forms\Components\Select::make('modules')
                    ->label('Additional modules')
                    ->helperText('Project managers always have Tasks. Select any other modules they may access.')
                    ->options(AdminModule::additionalOptionsForProjectManager())
                    ->multiple()
                    ->native(false)
                    ->searchable()
                    ->visible(fn (callable $get): bool => ! $customersOnly && User::formStateIncludesProjectManagerRole(
                        is_array($get('roles')) ? $get('roles') : null
                    ))
                    ->dehydrated(fn (callable $get): bool => ! $customersOnly && User::formStateIncludesProjectManagerRole(
                        is_array($get('roles')) ? $get('roles') : null
                    )),

                Forms\Components\Select::make('homepage_module')
                    ->label('Homepage')
                    ->helperText('Opened after login and when the logo is clicked.')
                    ->options(AdminModule::options())
                    ->native(false)
                    ->searchable()
                    ->placeholder('Dashboard')
                    ->visible(fn (callable $get): bool => ! $customersOnly
                        && filled($get('roles'))
                        && ! User::formStateIncludesCustomerRole($get('roles')))
                    ->dehydrated(fn (callable $get): bool => ! $customersOnly
                        && filled($get('roles'))
                        && ! User::formStateIncludesCustomerRole($get('roles'))),

                Section::make('In-app notifications')
                    ->description('Role defaults apply unless you force On or Off.')
                    ->schema(
                        collect(NotificationType::cases())
                            ->map(fn (NotificationType $type): Forms\Components\Select => Forms\Components\Select::make('notification_override_'.$type->value)
                                ->label($type->label())
                                ->options([
                                    'default' => 'Role default',
                                    'on' => 'Always on',
                                    'off' => 'Always off',
                                ])
                                ->default('default')
                                ->native(false)
                                ->required())
                            ->all()
                    )
                    ->columns(3)
                    ->visible(fn (callable $get): bool => ! $customersOnly
                        && filled($get('roles'))
                        && ! User::formStateIncludesCustomerRole($get('roles')))
                    ->dehydrated(fn (callable $get): bool => ! $customersOnly
                        && filled($get('roles'))
                        && ! User::formStateIncludesCustomerRole($get('roles'))),

                Forms\Components\Select::make('customer_level_id')
                    ->relationship('customerLevel', 'name')
                    ->searchable()
                    ->preload()
                    ->label('Price group')
                    ->placeholder('Select price group')
                    ->visible($isCustomerContext)
                    ->dehydrated($isCustomerContext),

                Forms\Components\Toggle::make('is_stable_forecast')
                    ->label('Stable forecast customer')
                    ->helperText('Demand floor never drops below their typical order rhythm (e.g. BIKINIS BROS).')
                    ->visible($isCustomerContext)
                    ->dehydrated($isCustomerContext),

                Forms\Components\CheckboxList::make('visible_collection_ids')
                    ->label('Visible collections')
                    ->options(fn (): array => Collection::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->default(fn (): array => Collection::query()->orderBy('id')->pluck('id')->all())
                    ->columns(2)
                    ->bulkToggleable()
                    ->helperText('Checked collections are shown to this customer, including product documents. Everyone starts with all collections.')
                    ->visible($isCustomerContext)
                    ->dehydrated($isCustomerContext)
                    ->columnSpanFull(),

                Forms\Components\Select::make('vat_rate_id')
                    ->label('PVM/VAT classificator')
                    ->options(fn (): array => VatRate::query()
                        ->orderBy('classificator')
                        ->get()
                        ->mapWithKeys(fn (VatRate $rate): array => [
                            $rate->id => VatRateResolver::optionLabel($rate),
                        ])
                        ->all())
                    ->default(fn (): ?int => VatRate::query()->where('classificator', 'PVM1')->value('id')
                        ?? VatRate::query()->orderBy('id')->value('id'))
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->visible($isCustomerContext)
                    ->dehydrated($isCustomerContext),

                Forms\Components\Select::make('invoice_language')
                    ->label('Invoice language')
                    ->options(InvoiceLanguage::options())
                    ->default(InvoiceLanguage::English->value)
                    ->native(false)
                    ->visible($isCustomerContext)
                    ->dehydrated($isCustomerContext),

                Forms\Components\TextInput::make('payment_term')
                    ->label('Payment term')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(Invoice::DEFAULT_PAYMENT_TERM_DAYS)
                    ->suffix('days')
                    ->helperText('Number of days until payment is due. Default is '.Invoice::DEFAULT_PAYMENT_TERM_DAYS.' days.')
                    ->visible($isCustomerContext)
                    ->dehydrated($isCustomerContext),

                Section::make('Company')
                    ->description('Company name identifies the customer. Other company details are optional.')
                    ->visible($isCustomerContext)
                    ->schema([
                        Forms\Components\TextInput::make('company_name')
                            ->maxLength(255)
                            ->label('Company name')
                            ->required(fn (callable $get, ?User $record): bool => self::customerOnlyAccount($customersOnly, $get, $record))
                            ->columnSpanFull(),

                        Forms\Components\Select::make('company_country')
                            ->label('Company country')
                            ->options(OriginCountry::options())
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function (?string $state, callable $set): void {
                                $country = strtolower(trim((string) $state));
                                $isLt = in_array($country, ['lithuania', 'lietuva', 'lt'], true);
                                $set('export', ! $isLt && filled($state));
                                $set(
                                    'vat_rate_id',
                                    VatRate::query()
                                        ->where('classificator', $isLt || blank($state) ? 'PVM1' : 'PVM13')
                                        ->value('id'),
                                );
                            })
                            ->columnSpanFull(),

                        Forms\Components\Checkbox::make('export')
                            ->label('Export')
                            ->inline(false)
                            ->live()
                            ->afterStateUpdated(function (?bool $state, callable $set): void {
                                $set(
                                    'vat_rate_id',
                                    VatRate::query()
                                        ->where('classificator', $state ? 'PVM13' : 'PVM1')
                                        ->value('id'),
                                );
                            })
                            ->columnSpanFull(),

                        Forms\Components\Checkbox::make('no_shipping')
                            ->label('No shipping')
                            ->helperText('Goods already on site / pickup. Warehouse gets the no-shipping email template; Shipped is skipped — go Confirmed → Completed (invoice on Completed).')
                            ->inline(false)
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('company_address')
                            ->rows(3)
                            ->maxLength(2000)
                            ->label('Company address')
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('company_code')
                            ->maxLength(100)
                            ->label('Company code'),

                        Forms\Components\TextInput::make('company_vat')
                            ->maxLength(100)
                            ->label('Company VAT'),

                        Forms\Components\Repeater::make('shippingAddresses')
                            ->relationship()
                            ->label('Shipping addresses')
                            ->helperText('One or more delivery addresses. Mark exactly one as default (auto if only one).')
                            ->schema([
                                Forms\Components\TextInput::make('label')
                                    ->label('Label')
                                    ->maxLength(255)
                                    ->placeholder('Warehouse / HQ / …'),

                                Forms\Components\Toggle::make('is_default')
                                    ->label('Default')
                                    ->inline(false)
                                    ->default(false),

                                Forms\Components\TextInput::make('company_name')
                                    ->label('Company name')
                                    ->maxLength(255)
                                    ->columnSpanFull(),

                                Forms\Components\Textarea::make('address')
                                    ->label('Address')
                                    ->rows(2)
                                    ->required()
                                    ->columnSpanFull(),

                                Forms\Components\TextInput::make('company_code')
                                    ->label('Company code')
                                    ->maxLength(100),

                                Forms\Components\TextInput::make('company_vat')
                                    ->label('VAT')
                                    ->maxLength(100),

                                Forms\Components\TextInput::make('email')
                                    ->label('Email')
                                    ->email()
                                    ->maxLength(255),

                                Forms\Components\TextInput::make('phone')
                                    ->label('Phone')
                                    ->tel()
                                    ->maxLength(255),

                                Forms\Components\Hidden::make('source')
                                    ->default('manual'),
                            ])
                            ->columns(2)
                            ->defaultItems(0)
                            ->addActionLabel('Add shipping address')
                            ->collapsible()
                            ->itemLabel(fn (array $state): string => filled($state['label'] ?? null)
                                ? (string) $state['label']
                                : (filled($state['address'] ?? null)
                                    ? Str::limit((string) $state['address'], 40)
                                    : 'Shipping address'))
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table, bool $customersOnly = false): Table
    {
        $nameColumn = DoubleClickCellEdit::enable(
            Tables\Columns\TextColumn::make('name')
                ->label('Name')
                ->formatStateUsing(fn ($state, User $record): string => $record->fullName() !== '' ? $record->fullName() : '—')
                ->searchable(query: function (Builder $query, string $search): Builder {
                    $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';

                    return $query->where(function (Builder $inner) use ($term): void {
                        $inner
                            ->where('name', 'like', $term)
                            ->orWhere('surname', 'like', $term)
                            ->orWhere('company_name', 'like', $term)
                            ->orWhereRaw(
                                "TRIM(CONCAT(COALESCE(name, ''), ' ', COALESCE(surname, ''))) like ?",
                                [$term],
                            );
                    });
                })
                ->sortable(query: function (Builder $query, string $direction): Builder {
                    return $query
                        ->orderBy('name', $direction)
                        ->orderBy('surname', $direction);
                })
                ->toggleable(isToggledHiddenByDefault: $customersOnly),
            'full_name',
        );

        $companyColumn = DoubleClickCellEdit::enable(
            Tables\Columns\TextColumn::make('company_name')
                ->label('Company')
                ->searchable()
                ->sortable()
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: false),
            'company_name',
        );

        // Customers: company first (name hidden by default). Staff/users: name first.
        $columns = [
            ...($customersOnly
                ? [$companyColumn, $nameColumn]
                : [$nameColumn, $companyColumn]),
            DoubleClickCellEdit::enable(
                Tables\Columns\TextColumn::make('email')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),
                'email',
            ),
            Tables\Columns\ToggleColumn::make('is_active')
                ->label('Active')
                ->onColor('success')
                ->offColor('gray')
                ->sortable()
                ->disabled(fn (User $record): bool => $record->isLastAdmin() && $record->isActive())
                ->tooltip(fn (User $record): ?string => $record->isLastAdmin() && $record->isActive()
                    ? 'Cannot deactivate the last admin'
                    : null),
        ];

        if (! $customersOnly) {
            $columns[] = Tables\Columns\TextColumn::make('roles_display')
                ->label('Role')
                ->badge()
                ->getStateUsing(function (User $record): array {
                    $roles = $record->roles->pluck('name');

                    if (! auth()->user()?->isAdmin()) {
                        $roles = $roles->reject(
                            fn (mixed $name): bool => (string) $name === User::ROLE_ADMIN,
                        );
                    }

                    return $roles
                        ->map(fn (mixed $name): string => (string) $name)
                        ->values()
                        ->all();
                });
        }

        $columns = [
            ...$columns,
            Tables\Columns\SelectColumn::make('customer_level_id')
                ->label('Price group')
                ->options(fn (): array => CustomerLevel::query()->orderBy('name')->pluck('name', 'id')->all())
                ->placeholder('—')
                ->selectablePlaceholder(true)
                ->disabled(fn (User $record): bool => ! $customersOnly && ! $record->hasRole(User::ROLE_CUSTOMER))
                ->rules(['nullable', 'integer', 'exists:customer_levels,id'])
                ->sortable(),

            Tables\Columns\SelectColumn::make('company_country')
                ->label('Country')
                ->options(fn (): array => OriginCountry::options())
                ->searchableOptions()
                ->placeholder('—')
                ->selectablePlaceholder(true)
                ->disabled(fn (User $record): bool => ! $customersOnly && ! $record->hasRole(User::ROLE_CUSTOMER))
                ->rules(['nullable', 'string', 'max:255'])
                ->sortable()
                ->afterStateUpdated(function (User $record, mixed $state): void {
                    $country = strtolower(trim((string) ($state ?? '')));
                    $isLt = in_array($country, ['lithuania', 'lietuva', 'lt'], true);
                    $record->update([
                        'export' => filled($state) && ! $isLt,
                        'vat_rate_id' => VatRate::query()
                            ->where('classificator', blank($state) || $isLt ? 'PVM1' : 'PVM13')
                            ->value('id'),
                    ]);
                }),

            Tables\Columns\TextColumn::make('vatRate.classificator')
                ->label('PVM/VAT')
                ->placeholder('—')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),

            Tables\Columns\TextColumn::make('invoice_language')
                ->label('Invoice lang.')
                ->formatStateUsing(fn (?string $state): string => InvoiceLanguage::normalize($state)->label())
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),

            DoubleClickCellEdit::enable(
                Tables\Columns\TextColumn::make('payment_term')
                    ->label('Payment term')
                    ->formatStateUsing(fn (mixed $state): string => ((int) (filled($state) ? $state : Invoice::DEFAULT_PAYMENT_TERM_DAYS)).' days')
                    ->placeholder(Invoice::DEFAULT_PAYMENT_TERM_DAYS.' days')
                    ->sortable()
                    ->toggleable(),
                'payment_term',
            ),

            ...($customersOnly ? [
                Tables\Columns\TextColumn::make('orders_count')
                    ->label('Orders')
                    ->counts('orders')
                    ->sortable()
                    ->alignEnd()
                    ->url(fn (User $record): string => OrderResource::getUrl('index', [
                        'filters' => [
                            'user_id' => [
                                'value' => (string) $record->getKey(),
                            ],
                        ],
                    ]))
                    ->color('primary')
                    ->tooltip('Open orders for this customer'),

                Tables\Columns\TextColumn::make('orders_max_order_date')
                    ->label('Last order')
                    ->date()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
            ] : []),

            Tables\Columns\TextColumn::make('password_changed_at')
                ->label('Password set')
                ->dateTime()
                ->placeholder('—')
                ->sortable()
                ->toggleable(),

            Tables\Columns\TextColumn::make('last_login_at')
                ->label('Last login')
                ->dateTime()
                ->placeholder('—')
                ->sortable()
                ->toggleable(),

            Tables\Columns\TextColumn::make('created_at')
                ->dateTime()
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
        ];

        $filters = [];

        if (! $customersOnly) {
            $filters[] = SelectFilter::make('party_type')
                ->label('Type')
                ->placeholder('All')
                ->options([
                    'customer' => 'Customer',
                    'staff' => 'Staff',
                ])
                ->default('customer')
                ->native(false)
                ->query(function (Builder $query, array $data): void {
                    $value = $data['value'] ?? null;
                    if ($value === 'customer') {
                        $query->role(User::ROLE_CUSTOMER);

                        return;
                    }

                    if ($value === 'staff') {
                        $query->whereDoesntHave(
                            'roles',
                            fn (Builder $roles): Builder => $roles->where('name', User::ROLE_CUSTOMER),
                        );
                    }
                });

            $filters[] = SelectFilter::make('roles')
                ->label('Role')
                ->placeholder('All')
                ->relationship(
                    'roles',
                    'name',
                    function (Builder $query): Builder {
                        $names = auth()->user()?->assignableRoleNames() ?? [];

                        return $query
                            ->where('guard_name', 'web')
                            ->when(
                                $names === [],
                                fn (Builder $q): Builder => $q->whereRaw('0 = 1'),
                                fn (Builder $q): Builder => $q->whereIn('name', $names),
                            )
                            ->orderBy('name');
                    },
                )
                ->multiple()
                ->preload()
                ->searchable()
                ->native(false);
        }

        $filters = [
            ...$filters,
            SelectFilter::make('is_active')
                ->label('Status')
                ->placeholder('All')
                ->options([
                    '1' => 'Active',
                    '0' => 'Inactive',
                ])
                ->default('1')
                ->native(false),

            SelectFilter::make('customer_level_id')
                ->label('Price group')
                ->placeholder('All')
                ->relationship('customerLevel', 'name')
                ->searchable()
                ->preload()
                ->native(false),

            SelectFilter::make('company_country')
                ->label('Country')
                ->placeholder('All')
                ->options(fn (): array => OriginCountry::options())
                ->searchable()
                ->preload()
                ->native(false),

            Filter::make('name_surname')
                ->label('Search')
                ->schema([
                    Forms\Components\TextInput::make('q')
                        ->label('Search')
                        ->placeholder('Name / company…'),
                ])
                ->query(function (Builder $query, array $data): void {
                    $q = trim((string) ($data['q'] ?? ''));
                    if ($q === '') {
                        return;
                    }

                    $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';

                    $query->where(function (Builder $inner) use ($term): void {
                        $inner
                            ->where('name', 'like', $term)
                            ->orWhere('surname', 'like', $term)
                            ->orWhere('company_name', 'like', $term)
                            ->orWhereRaw(
                                "TRIM(CONCAT(COALESCE(name, ''), ' ', COALESCE(surname, ''))) like ?",
                                [$term],
                            );
                    });
                })
                ->indicateUsing(function (array $data): array {
                    if (! filled($data['q'] ?? null)) {
                        return [];
                    }

                    return ['Name: '.$data['q']];
                }),
        ];

        return $table
            ->columns($columns)
            ->filters($filters)
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns($customersOnly ? 4 : 6)
            ->deferFilters(false)
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->recordActions([
                Action::make('impersonate')
                    ->label('Log in as')
                    ->icon('heroicon-m-arrow-right-on-rectangle')
                    ->color('gray')
                    ->visible(fn (User $record): bool => ! $customersOnly && Impersonation::canImpersonate($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => 'Log in as '.$record->displayName())
                    ->modalDescription('You will see and use the system as this person. The activity log records when you start and stop, and marks later actions with your administrator account.')
                    ->modalSubmitActionLabel('Log in as')
                    ->action(function (User $record) {
                        try {
                            Impersonation::start($record);
                        } catch (RuntimeException $exception) {
                            Notification::make()
                                ->title('Cannot log in as this user')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        return redirect()->to(AdminHomepage::urlFor($record));
                    }),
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
        return parent::getEloquentQuery()->with(['customerLevel', 'vatRate', 'roles']);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canManageUsers() ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->canManageUsers() ?? false;
    }

    public static function canEdit($record): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $record instanceof User
            ? $actor->canEditUser($record)
            : false;
    }

    public static function canDelete($record): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $record instanceof User
            ? $actor->canDeleteUser($record)
            : false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    private static function personNameRequired(bool $customersOnly, callable $get, ?User $record): bool
    {
        return ! self::customerOnlyAccount($customersOnly, $get, $record);
    }

    private static function customerOnlyAccount(bool $customersOnly, callable $get, ?User $record): bool
    {
        if ($customersOnly) {
            return true;
        }

        $roles = $get('roles');
        if (is_array($roles) && $roles !== []) {
            return User::formStateIsCustomerOnly($roles);
        }

        return $record?->isCustomerOnly() ?? false;
    }
}
