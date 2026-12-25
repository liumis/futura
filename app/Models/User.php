<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\AdminModule;
use App\Enums\NotificationType;
use App\Services\AdminHomepage;
use App\Services\InAppNotificationPreferences;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;
use UnitEnum;

class User extends Authenticatable implements CanResetPasswordContract, FilamentUser, HasName
{
    /** @use HasFactory<UserFactory> */
    use CanResetPassword, HasFactory, HasRoles, Notifiable, SoftDeletes;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_ACCOUNTANT = 'accountant';

    public const ROLE_EMPLOYEE = 'employee';

    public const ROLE_CUSTOMER = 'customer';

    public const ROLE_PROJECT_MANAGER = 'project manager';

    /**
     * @return list<string>
     */
    public static function staffRoleNames(): array
    {
        return [
            self::ROLE_ADMIN,
            self::ROLE_MANAGER,
            self::ROLE_ACCOUNTANT,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->name === '') {
                $user->name = null;
            }

            if ($user->surname === '') {
                $user->surname = null;
            }

            if (is_string($user->email)) {
                $user->email = strtolower(trim($user->email));
            }

            if ($user->isDirty('password') && filled($user->getAttributes()['password'] ?? null)) {
                $user->password_changed_at = now();
            }
        });
    }

    public function recordLogin(): void
    {
        $this->forceFill(['last_login_at' => now()])->saveQuietly();
    }

    public function displayDateTime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (! $value instanceof \DateTimeInterface && ! is_string($value)) {
            return '—';
        }

        return Carbon::parse($value)
            ->timezone((string) config('app.display_timezone', 'Europe/Vilnius'))
            ->format('Y-m-d H:i');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        return match ($panel->getId()) {
            'admin' => $this->isStaff() || $this->isProjectManager(),
            'customer' => $this->hasRole(self::ROLE_CUSTOMER),
            default => false,
        };
    }

    public function isActive(): bool
    {
        return (bool) ($this->is_active ?? true);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN);
    }

    public function isManager(): bool
    {
        return $this->hasRole(self::ROLE_MANAGER);
    }

    public function isAccountant(): bool
    {
        return $this->hasRole(self::ROLE_ACCOUNTANT);
    }

    public function isProjectManager(): bool
    {
        return $this->hasRole(self::ROLE_PROJECT_MANAGER);
    }

    public function isStaff(): bool
    {
        return $this->hasAnyRole(self::staffRoleNames());
    }

    /**
     * Global menu editor: staff + project managers (not customers).
     */
    public function canCustomizeMenu(): bool
    {
        return $this->isStaff() || $this->isProjectManager();
    }

    /**
     * Additional admin modules assigned to a project manager (Tasks is always included).
     *
     * @return list<string>
     */
    public function assignedModuleValues(): array
    {
        $values = [];

        foreach ((array) ($this->modules ?? []) as $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }

            if (AdminModule::tryFrom($value) === null) {
                continue;
            }

            $values[] = $value;
        }

        return array_values(array_unique($values));
    }

    public function canAccessModule(AdminModule|string $module): bool
    {
        if ($this->isStaff()) {
            return true;
        }

        if (! $this->isProjectManager()) {
            return false;
        }

        $resolved = $module instanceof AdminModule
            ? $module
            : AdminModule::tryFrom($module);

        if ($resolved === null) {
            return false;
        }

        if ($resolved === AdminModule::defaultForProjectManager()) {
            return true;
        }

        return in_array($resolved->value, $this->assignedModuleValues(), true);
    }

    public function homepageUrl(): string
    {
        return AdminHomepage::urlFor($this);
    }

    /**
     * @return array<string, string>
     */
    public function homepageModuleOptions(): array
    {
        return AdminHomepage::optionsFor($this);
    }

    public function canAccessNavigationGroup(null|string|UnitEnum $group): bool
    {
        if ($this->isStaff()) {
            return true;
        }

        $groupName = match (true) {
            $group instanceof AdminModule => $group->navigationGroup(),
            $group instanceof \BackedEnum => (string) $group->value,
            is_string($group) => $group,
            default => null,
        };

        // Catalog items live under Products and orders; either module grants the group.
        if (is_string($groupName) && in_array($groupName, ['Products and orders', 'Orders', 'Catalog'], true)) {
            return $this->canAccessModule(AdminModule::Orders)
                || $this->canAccessModule(AdminModule::Catalog);
        }

        $module = AdminModule::tryFromNavigationGroup($group);

        return $module !== null && $this->canAccessModule($module);
    }

    public function isLastAdmin(): bool
    {
        if (! $this->isAdmin()) {
            return false;
        }

        return ! static::query()
            ->role(self::ROLE_ADMIN)
            ->where('is_active', true)
            ->whereKeyNot($this->getKey())
            ->exists();
    }

    /**
     * Roles the authenticated actor may assign when creating/editing users.
     *
     * @return list<string>
     */
    public function assignableRoleNames(): array
    {
        if ($this->isAdmin()) {
            return [
                self::ROLE_ADMIN,
                self::ROLE_MANAGER,
                self::ROLE_ACCOUNTANT,
                self::ROLE_EMPLOYEE,
                self::ROLE_CUSTOMER,
                self::ROLE_PROJECT_MANAGER,
            ];
        }

        if ($this->isManager()) {
            return [
                self::ROLE_MANAGER,
                self::ROLE_ACCOUNTANT,
                self::ROLE_EMPLOYEE,
                self::ROLE_CUSTOMER,
                self::ROLE_PROJECT_MANAGER,
            ];
        }

        if ($this->isAccountant()) {
            return [
                self::ROLE_ACCOUNTANT,
                self::ROLE_EMPLOYEE,
                self::ROLE_CUSTOMER,
                self::ROLE_PROJECT_MANAGER,
            ];
        }

        return [];
    }

    public function canManageUsers(): bool
    {
        return $this->isStaff();
    }

    public function canUnblockLoginIps(): bool
    {
        return $this->isStaff();
    }

    public function canEditUser(self $target): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if ($this->isManager()) {
            return ! $target->isAdmin();
        }

        if ($this->isAccountant()) {
            return ! $target->hasAnyRole([self::ROLE_ADMIN, self::ROLE_MANAGER]);
        }

        return false;
    }

    public function canDeleteUser(self $target): bool
    {
        if ($target->isLastAdmin()) {
            return false;
        }

        if ($this->isAdmin()) {
            return true;
        }

        if ($this->isManager()) {
            return ! $target->isAdmin();
        }

        if ($this->isAccountant()) {
            return ! $target->hasAnyRole([self::ROLE_ADMIN, self::ROLE_MANAGER]);
        }

        return false;
    }

    /**
     * @param  list<int|string>  $roleIdsOrNames
     * @return list<int>
     */
    public function filterAssignableRoleIds(array $roleIdsOrNames): array
    {
        $assignable = $this->assignableRoleNames();
        if ($assignable === [] || $roleIdsOrNames === []) {
            return [];
        }

        $roles = Role::query()
            ->where('guard_name', 'web')
            ->where(function ($query) use ($roleIdsOrNames): void {
                $ids = [];
                $names = [];
                foreach ($roleIdsOrNames as $value) {
                    if (is_numeric($value)) {
                        $ids[] = (int) $value;
                    } elseif (is_string($value) && $value !== '') {
                        $names[] = $value;
                    }
                }

                if ($ids !== []) {
                    $query->orWhereIn('id', $ids);
                }
                if ($names !== []) {
                    $query->orWhereIn('name', $names);
                }
            })
            ->get(['id', 'name']);

        return $roles
            ->filter(fn (Role $role): bool => in_array($role->name, $assignable, true))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function getFilamentName(): string
    {
        return $this->displayName();
    }

    public function fullName(): string
    {
        return trim(($this->name ?? '').' '.($this->surname ?? ''));
    }

    public function displayName(): string
    {
        $fullName = $this->fullName();

        if ($fullName !== '') {
            return $fullName;
        }

        if (filled($this->company_name)) {
            return (string) $this->company_name;
        }

        return (string) ($this->email ?? '');
    }

    /**
     * @return array<int, string>
     */
    public static function optionsByFullName(): array
    {
        return static::query()
            ->orderBy('name')
            ->orderBy('surname')
            ->get(['id', 'name', 'surname', 'email'])
            ->mapWithKeys(fn (self $user): array => [
                $user->getKey() => $user->displayName(),
            ])
            ->all();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'surname',
        'email',
        'is_active',
        'phone',
        'password',
        'customer_level_id',
        'is_stable_forecast',
        'restrict_collections',
        'vat_rate_id',
        'invoice_language',
        'payment_term',
        'company_name',
        'company_country',
        'export',
        'no_shipping',
        'company_address',
        'company_shipping_address',
        'company_code',
        'company_vat',
        'notification_overrides',
        'modules',
        'homepage_module',
        'dashboard_layout',
        'order_create_draft',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'export' => 'boolean',
            'no_shipping' => 'boolean',
            'is_stable_forecast' => 'boolean',
            'restrict_collections' => 'boolean',
            'collection_catalog_invited_at' => 'datetime',
            'payment_term' => 'integer',
            'notification_overrides' => 'array',
            'modules' => 'array',
            'dashboard_layout' => 'array',
            'order_create_draft' => 'array',
            'deleted_at' => 'datetime',
        ];
    }

    public function wantsNotification(NotificationType $type): bool
    {
        return InAppNotificationPreferences::userWants($this, $type);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<CustomerShippingAddress, $this>
     */
    public function shippingAddresses(): HasMany
    {
        return $this->hasMany(CustomerShippingAddress::class)->orderByDesc('is_default')->orderBy('id');
    }

    /**
     * @return HasOne<CustomerShippingAddress, $this>
     */
    public function defaultShippingAddress(): HasOne
    {
        return $this->hasOne(CustomerShippingAddress::class)->where('is_default', true);
    }

    /**
     * Documents assigned to this customer for the self-service Documents section.
     */
    public function assignedDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'document_customers');
    }

    /**
     * Collections this customer may see when visibility is restricted.
     * When restrict_collections is false, the customer sees every collection.
     *
     * @return BelongsToMany<Collection, $this>
     */
    public function visibleCollections(): BelongsToMany
    {
        return $this->belongsToMany(Collection::class, 'collection_user');
    }

    public function canSeeCollection(Collection|int $collection): bool
    {
        if (! $this->hasRole(self::ROLE_CUSTOMER) || ! $this->restrict_collections) {
            return true;
        }

        $id = $collection instanceof Collection ? (int) $collection->getKey() : $collection;

        return $this->visibleCollections()->whereKey($id)->exists();
    }

    /**
     * @param  list<int|string>  $selectedIds
     */
    public function syncVisibleCollections(array $selectedIds): void
    {
        $selected = collect($selectedIds)
            ->map(fn (int|string $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique();
        $all = Collection::query()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id);
        $chosen = $all->intersect($selected)->values();
        $restrict = $chosen->all() !== $all->all();

        $this->forceFill(['restrict_collections' => $restrict])->save();
        $this->visibleCollections()->sync($restrict ? $chosen->all() : []);
    }

    public function customerLevel(): BelongsTo
    {
        return $this->belongsTo(CustomerLevel::class);
    }

    public function vatRate(): BelongsTo
    {
        return $this->belongsTo(VatRate::class);
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function documentConfirmations(): HasMany
    {
        return $this->hasMany(DocumentConfirmation::class);
    }

    public function navigationGroups(): HasMany
    {
        return $this->hasMany(UserNavigationGroup::class);
    }

    public function navigationItems(): HasMany
    {
        return $this->hasMany(UserNavigationItem::class);
    }

    /**
     * Lithuania domestic customers (export=false, or country/VAT LT when export unset).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLithuaniaMarket($query)
    {
        return $query->where(function ($builder): void {
            $builder
                ->where('export', false)
                ->orWhere(function ($fallback): void {
                    $fallback
                        ->whereNull('export')
                        ->where(function ($geo): void {
                            $geo
                                ->whereRaw('LOWER(TRIM(COALESCE(company_country, ""))) in (?, ?, ?)', ['lithuania', 'lietuva', 'lt'])
                                ->orWhereRaw("UPPER(REPLACE(COALESCE(company_vat, ''), ' ', '')) like 'LT%'");
                        });
                });
        });
    }

    /**
     * Export / abroad customers (export=true, or non-LT country when export unset).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeExportMarket($query)
    {
        return $query->where(function ($builder): void {
            $builder
                ->where('export', true)
                ->orWhere(function ($fallback): void {
                    $fallback
                        ->whereNull('export')
                        ->whereRaw('LOWER(TRIM(COALESCE(company_country, ""))) not in (?, ?, ?)', ['lithuania', 'lietuva', 'lt'])
                        ->whereRaw("UPPER(REPLACE(COALESCE(company_vat, ''), ' ', '')) not like 'LT%'");
                });
        });
    }

    /**
     * Customer collects / goods already on site — skip DSV shipping flow.
     */
    public function hasNoShipping(): bool
    {
        return (bool) $this->no_shipping;
    }

    /**
     * @param  array<int|string>|null  $rolesState  Role ids from Filament, or legacy name strings
     */
    public static function formStateIncludesCustomerRole(?array $rolesState): bool
    {
        return self::formStateIncludesRole($rolesState, self::ROLE_CUSTOMER);
    }

    /**
     * @param  array<int|string>|null  $rolesState  Role ids from Filament, or legacy name strings
     */
    public static function formStateIsCustomerOnly(?array $rolesState): bool
    {
        if (! self::formStateIncludesCustomerRole($rolesState)) {
            return false;
        }

        foreach ([...self::staffRoleNames(), self::ROLE_EMPLOYEE, self::ROLE_PROJECT_MANAGER] as $roleName) {
            if (self::formStateIncludesRole($rolesState, $roleName)) {
                return false;
            }
        }

        return true;
    }

    public function isCustomerOnly(): bool
    {
        return $this->hasRole(self::ROLE_CUSTOMER)
            && ! $this->isStaff()
            && ! $this->isProjectManager()
            && ! $this->hasRole(self::ROLE_EMPLOYEE);
    }

    public function ensureDefaultPaymentTerm(): void
    {
        if ($this->payment_term !== null) {
            return;
        }

        $this->forceFill([
            'payment_term' => Invoice::DEFAULT_PAYMENT_TERM_DAYS,
        ])->save();
    }

    /**
     * @param  array<int|string>|null  $rolesState  Role ids from Filament, or legacy name strings
     */
    public static function formStateIncludesProjectManagerRole(?array $rolesState): bool
    {
        return self::formStateIncludesRole($rolesState, self::ROLE_PROJECT_MANAGER);
    }

    /**
     * @param  array<int|string>|null  $rolesState  Role ids from Filament, or legacy name strings
     */
    public static function formStateIncludesRole(?array $rolesState, string $roleName): bool
    {
        if ($rolesState === null || $rolesState === []) {
            return false;
        }

        $role = Role::query()
            ->where('name', $roleName)
            ->where('guard_name', 'web')
            ->first();

        if ($role === null) {
            return false;
        }

        foreach ($rolesState as $value) {
            if (is_string($value) && $value === $roleName) {
                return true;
            }
            if ((int) $value === (int) $role->getKey()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>|null  $modules
     * @return list<string>|null
     */
    public static function normalizeAssignableModules(?array $modules): ?array
    {
        if ($modules === null || $modules === []) {
            return null;
        }

        $allowed = array_keys(AdminModule::additionalOptionsForProjectManager());
        $normalized = [];

        foreach ($modules as $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }

            if (! in_array($value, $allowed, true)) {
                continue;
            }

            $normalized[] = $value;
        }

        $normalized = array_values(array_unique($normalized));

        return $normalized === [] ? null : $normalized;
    }
}
