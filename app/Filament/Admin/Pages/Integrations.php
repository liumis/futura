<?php

namespace App\Filament\Admin\Pages;

use App\Enums\CalendarConnectionStatus;
use App\Enums\CalendarProvider;
use App\Jobs\RenewMicrosoftCalendarSubscriptions;
use App\Jobs\SyncMicrosoftCalendarChanges;
use App\Models\CalendarConnection;
use App\Models\DokobitSetting;
use App\Models\SharepointSetting;
use App\Services\Calendar\MicrosoftCalendarProvider;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use UnitEnum;

class Integrations extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?string $navigationLabel = 'Integrations';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Integrations';

    protected static ?string $slug = 'integrations';

    protected string $view = 'filament.admin.pages.integrations';

    #[Url(as: 'tab')]
    public string $activeIntegration = 'dokobit';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        if (! in_array($this->activeIntegration, ['dokobit', 'sharepoint', 'outlook'], true)) {
            $this->activeIntegration = 'dokobit';
        }

        $dokobit = DokobitSetting::instance();
        $sharepoint = SharepointSetting::instance();
        $connection = $this->connection();

        $this->form->fill([
            'active_environment' => $dokobit->active_environment ?: DokobitSetting::ENVIRONMENT_LIVE,
            'live_access_token' => null,
            'live_api_url' => $dokobit->live_api_url ?: DokobitSetting::DEFAULT_LIVE_API_URL,
            'prod_access_token' => null,
            'prod_api_url' => $dokobit->prod_api_url ?: DokobitSetting::DEFAULT_PROD_API_URL,
            'is_enabled' => $sharepoint->is_enabled,
            'tenant_id' => $sharepoint->tenant_id,
            'client_id' => $sharepoint->client_id,
            'client_secret' => null,
            'site_url' => $sharepoint->site_url,
            'site_id' => $sharepoint->site_id,
            'drive_id' => $sharepoint->drive_id,
            'document_library' => $sharepoint->document_library,
            'root_folder_path' => $sharepoint->root_folder_path,
            'calendar_id' => $connection?->calendar_id,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $connection = $this->connection();
        $calendarOptions = [];

        if ($connection !== null && $connection->isActive()) {
            try {
                $calendarOptions = collect(app(MicrosoftCalendarProvider::class)->listCalendars($connection))
                    ->mapWithKeys(fn (array $row): array => [$row['id'] => $row['name'].($row['is_default'] ? ' (default)' : '')])
                    ->all();
            } catch (\Throwable $exception) {
                Notification::make()
                    ->title('Could not load calendars')
                    ->body($exception->getMessage())
                    ->warning()
                    ->send();
            }
        }

        return $schema
            ->statePath('data')
            ->components([
                Tabs::make('Integrations')
                    ->livewireProperty('activeIntegration')
                    ->contained(false)
                    ->tabs([
                        'dokobit' => Tab::make('Dokobit')
                            ->icon('heroicon-o-key')
                            ->schema($this->dokobitSchema()),
                        'sharepoint' => Tab::make('SharePoint')
                            ->icon('heroicon-o-cloud')
                            ->schema($this->sharepointSchema()),
                        'outlook' => Tab::make('Outlook Calendar')
                            ->icon('heroicon-o-calendar-days')
                            ->schema($this->outlookSchema($connection, $calendarOptions)),
                    ]),
            ]);
    }

    /**
     * @return array<int, Section>
     */
    protected function dokobitSchema(): array
    {
        return [
            Section::make('Active environment')
                ->description('Choose which Dokobit credentials the system uses for signing and API calls.')
                ->schema([
                    Select::make('active_environment')
                        ->label('Environment')
                        ->options([
                            DokobitSetting::ENVIRONMENT_LIVE => 'Sandbox',
                            DokobitSetting::ENVIRONMENT_PROD => 'Production',
                        ])
                        ->required()
                        ->native(false)
                        ->helperText('Sandbox rejects real Mobile-ID / Smart-ID credentials. Use Dokobit test numbers only (see note below).'),
                ]),

            Section::make('Sandbox testing')
                ->description('Sandbox cannot verify real personal codes or phone numbers. Use Dokobit test identities, or a Smart-ID DEMO app account.')
                ->schema([
                    Forms\Components\Placeholder::make('sandbox_test_data')
                        ->label('Example test identities')
                        ->content(new HtmlString(
                            '<ul class="list-disc pl-5 space-y-1 text-sm">'
                            .'<li><strong>Mobile-ID:</strong> phone <code>+37200000766</code>, personal code <code>60001019906</code></li>'
                            .'<li><strong>Smart-ID (LT):</strong> personal code <code>30303039914</code>, country <code>LT</code></li>'
                            .'<li>Full list: <a class="underline" href="https://dokobitbysignicat.zendesk.com/hc/en-us/articles/20067528968476-Mobile-ID-and-Smart-ID-test-data" target="_blank" rel="noopener">Dokobit Mobile-ID / Smart-ID test data</a></li>'
                            .'<li>For production signing with real IDs, switch Environment to <strong>Production</strong> and use a production access token.</li>'
                            .'</ul>'
                        )),
                ]),

            Section::make('Sandbox')
                ->description('Sandbox / test credentials from dokobit.com (gateway-sandbox).')
                ->schema([
                    TextInput::make('live_access_token')
                        ->label('Access token')
                        ->password()
                        ->revealable()
                        ->autocomplete('new-password')
                        ->maxLength(2000)
                        ->helperText('Leave blank to keep the current token.')
                        ->dehydrated(fn (?string $state): bool => filled($state)),

                    TextInput::make('live_api_url')
                        ->label('API base URL')
                        ->url()
                        ->maxLength(255)
                        ->placeholder(DokobitSetting::DEFAULT_LIVE_API_URL)
                        ->helperText('Default: '.DokobitSetting::DEFAULT_LIVE_API_URL),
                ]),

            Section::make('Production')
                ->description('Live production credentials from dokobit.com.')
                ->schema([
                    TextInput::make('prod_access_token')
                        ->label('Access token')
                        ->password()
                        ->revealable()
                        ->autocomplete('new-password')
                        ->maxLength(2000)
                        ->helperText('Leave blank to keep the current token.')
                        ->dehydrated(fn (?string $state): bool => filled($state)),

                    TextInput::make('prod_api_url')
                        ->label('API base URL')
                        ->url()
                        ->maxLength(255)
                        ->placeholder(DokobitSetting::DEFAULT_PROD_API_URL)
                        ->helperText('Default: '.DokobitSetting::DEFAULT_PROD_API_URL),
                ]),
        ];
    }

    /**
     * @return array<int, Section>
     */
    protected function sharepointSchema(): array
    {
        return [
            Section::make('Connection')
                ->description('Enable SharePoint and enter Azure AD app credentials used for document integrations.')
                ->schema([
                    Toggle::make('is_enabled')
                        ->label('Enable SharePoint integration')
                        ->helperText('When off, document sync to SharePoint stays disabled even if credentials are saved.'),

                    TextInput::make('tenant_id')
                        ->label('Directory (tenant) ID')
                        ->maxLength(255)
                        ->placeholder('xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx')
                        ->helperText('From Microsoft Entra ID → Overview.'),

                    TextInput::make('client_id')
                        ->label('Application (client) ID')
                        ->maxLength(255)
                        ->placeholder('xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx'),

                    TextInput::make('client_secret')
                        ->label('Client secret')
                        ->password()
                        ->revealable()
                        ->autocomplete('new-password')
                        ->maxLength(2000)
                        ->placeholder(fn (): ?string => filled(SharepointSetting::instance()->client_secret)
                            ? '***************'
                            : null)
                        ->helperText(fn (): string => filled(SharepointSetting::instance()->client_secret)
                            ? 'Secret is already saved. Leave blank to keep it, or enter a new value to replace it.'
                            : 'Enter the client secret from Entra ID → App registrations → Certificates & secrets.')
                        ->dehydrated(fn (?string $state): bool => filled($state)
                            && $state !== '***************'),
                ]),

            Section::make('Site & library')
                ->description('Target site/library. Documents go to {root}/documents/{type}. Bank statements go to {root}/bank-statements/{year}/{month}. Invoices go to {root}/invoices/{year}/{month}.')
                ->schema([
                    TextInput::make('site_url')
                        ->label('Site URL')
                        ->url()
                        ->maxLength(500)
                        ->placeholder('https://contoso.sharepoint.com/sites/Documents')
                        ->helperText('Full SharePoint site URL. Preferred when Site ID is unknown.'),

                    TextInput::make('site_id')
                        ->label('Site ID')
                        ->maxLength(255)
                        ->helperText('Optional Microsoft Graph site ID. Used when set.'),

                    TextInput::make('document_library')
                        ->label('Document library name')
                        ->maxLength(255)
                        ->placeholder('Documents')
                        ->helperText('Display name of the library (e.g. Documents).'),

                    TextInput::make('drive_id')
                        ->label('Drive ID')
                        ->maxLength(255)
                        ->helperText('Optional Graph drive ID. Overrides library name when set.'),

                    TextInput::make('root_folder_path')
                        ->label('Root folder path')
                        ->maxLength(500)
                        ->placeholder('/SS Documents')
                        ->helperText('Optional prefix inside the library. Documents: {root}/documents/{type}/{file}. Bank statements: {root}/bank-statements/{year}/{month}/{file}. Invoices: {root}/invoices/{year}/{month}/{file}.'),
                ]),
        ];
    }

    /**
     * @param  array<string, string>  $calendarOptions
     * @return array<int, Section>
     */
    protected function outlookSchema(?CalendarConnection $connection, array $calendarOptions): array
    {
        return [
            Section::make('Connection')
                ->description('Connect your Microsoft Outlook calendar with delegated Calendars.ReadWrite permission. SharePoint file storage continues to use app-only credentials separately.')
                ->schema([
                    Placeholder::make('status')
                        ->label('Status')
                        ->content(function () use ($connection): string {
                            if (! MicrosoftCalendarProvider::isConfigured()) {
                                return 'OAuth is not configured. Set MICROSOFT_CALENDAR_* env vars (or SharePoint Entra app credentials as fallback).';
                            }
                            if ($connection === null) {
                                return 'Not connected.';
                            }

                            $status = $connection->status;
                            $statusLabel = $status instanceof CalendarConnectionStatus
                                ? $status->value
                                : (is_string($status) && $status !== '' ? $status : 'unknown');

                            return sprintf(
                                '%s — %s%s',
                                $statusLabel,
                                $connection->account_email ?: 'no email',
                                $connection->calendar_name ? ' / '.$connection->calendar_name : '',
                            );
                        }),

                    Select::make('calendar_id')
                        ->label('Outlook calendar')
                        ->options($calendarOptions)
                        ->searchable()
                        ->native(false)
                        ->visible(fn (): bool => $connection !== null && $connection->isActive())
                        ->helperText('Tasks with “Sync to Outlook” enabled are written to this calendar.'),
                ]),
        ];
    }

    protected function getHeaderActions(): array
    {
        $connection = $this->connection();

        return [
            Action::make('save')
                ->label('Save')
                ->color('primary')
                ->action(function (): void {
                    if ($this->activeIntegration === 'sharepoint') {
                        $this->saveSharepoint();

                        return;
                    }

                    $this->saveDokobit();
                })
                ->visible(fn (): bool => in_array($this->activeIntegration, ['dokobit', 'sharepoint'], true)),

            Action::make('connect')
                ->label('Connect Outlook')
                ->icon('heroicon-o-link')
                ->url(fn (): string => url('/oauth/microsoft/calendar/redirect'))
                ->visible(fn (): bool => $this->activeIntegration === 'outlook'
                    && MicrosoftCalendarProvider::isConfigured()
                    && ($connection === null || $connection->status === CalendarConnectionStatus::Disconnected)),

            Action::make('reconnect')
                ->label('Reconnect')
                ->icon('heroicon-o-arrow-path')
                ->url(fn (): string => url('/oauth/microsoft/calendar/redirect'))
                ->visible(fn (): bool => $this->activeIntegration === 'outlook'
                    && $connection !== null
                    && $connection->status !== CalendarConnectionStatus::Disconnected
                    && MicrosoftCalendarProvider::isConfigured()),

            Action::make('saveCalendar')
                ->label('Save calendar')
                ->action('saveCalendar')
                ->visible(fn (): bool => $this->activeIntegration === 'outlook'
                    && $connection !== null
                    && $connection->isActive()),

            Action::make('syncNow')
                ->label('Sync now')
                ->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    $connection = $this->connection();
                    if ($connection === null) {
                        return;
                    }
                    SyncMicrosoftCalendarChanges::dispatch($connection->getKey());
                    Notification::make()->title('Calendar sync queued')->success()->send();
                })
                ->visible(fn (): bool => $this->activeIntegration === 'outlook'
                    && $connection !== null
                    && $connection->isActive()),

            Action::make('disconnect')
                ->label('Disconnect')
                ->color('danger')
                ->requiresConfirmation()
                ->action('disconnect')
                ->visible(fn (): bool => $this->activeIntegration === 'outlook'
                    && $connection !== null
                    && $connection->status !== CalendarConnectionStatus::Disconnected),
        ];
    }

    public function saveDokobit(): void
    {
        $state = $this->form->getState();
        $settings = DokobitSetting::instance();

        $payload = [
            'active_environment' => ($state['active_environment'] ?? DokobitSetting::ENVIRONMENT_LIVE) === DokobitSetting::ENVIRONMENT_PROD
                ? DokobitSetting::ENVIRONMENT_PROD
                : DokobitSetting::ENVIRONMENT_LIVE,
            'live_api_url' => filled($state['live_api_url'] ?? null)
                ? rtrim((string) $state['live_api_url'], '/')
                : DokobitSetting::DEFAULT_LIVE_API_URL,
            'prod_api_url' => filled($state['prod_api_url'] ?? null)
                ? rtrim((string) $state['prod_api_url'], '/')
                : DokobitSetting::DEFAULT_PROD_API_URL,
        ];

        if (array_key_exists('live_access_token', $state) && filled($state['live_access_token'])) {
            $payload['live_access_token'] = (string) $state['live_access_token'];
        }

        if (array_key_exists('prod_access_token', $state) && filled($state['prod_access_token'])) {
            $payload['prod_access_token'] = (string) $state['prod_access_token'];
        }

        $settings->update($payload);

        Notification::make()
            ->title('Dokobit settings saved')
            ->success()
            ->send();
    }

    public function saveSharepoint(): void
    {
        $state = $this->form->getState();
        $settings = SharepointSetting::instance();

        $payload = [
            'is_enabled' => (bool) ($state['is_enabled'] ?? false),
            'tenant_id' => filled($state['tenant_id'] ?? null) ? trim((string) $state['tenant_id']) : null,
            'client_id' => filled($state['client_id'] ?? null) ? trim((string) $state['client_id']) : null,
            'site_url' => filled($state['site_url'] ?? null) ? rtrim(trim((string) $state['site_url']), '/') : null,
            'site_id' => filled($state['site_id'] ?? null) ? trim((string) $state['site_id']) : null,
            'drive_id' => filled($state['drive_id'] ?? null) ? trim((string) $state['drive_id']) : null,
            'document_library' => filled($state['document_library'] ?? null) ? trim((string) $state['document_library']) : null,
            'root_folder_path' => filled($state['root_folder_path'] ?? null) ? trim((string) $state['root_folder_path']) : null,
        ];

        if (array_key_exists('client_secret', $state) && filled($state['client_secret'])) {
            $payload['client_secret'] = (string) $state['client_secret'];
        }

        $settings->update($payload);

        $this->form->fill([
            ...($this->data ?? []),
            'is_enabled' => $settings->is_enabled,
            'tenant_id' => $settings->tenant_id,
            'client_id' => $settings->client_id,
            'client_secret' => null,
            'site_url' => $settings->site_url,
            'site_id' => $settings->site_id,
            'drive_id' => $settings->drive_id,
            'document_library' => $settings->document_library,
            'root_folder_path' => $settings->root_folder_path,
        ]);

        Notification::make()
            ->title('SharePoint settings saved')
            ->success()
            ->send();
    }

    public function saveCalendar(): void
    {
        $connection = $this->connection();
        if ($connection === null) {
            return;
        }

        $calendarId = $this->form->getState()['calendar_id'] ?? null;
        if (! filled($calendarId)) {
            Notification::make()->title('Select a calendar')->warning()->send();

            return;
        }

        $name = null;
        try {
            foreach (app(MicrosoftCalendarProvider::class)->listCalendars($connection) as $row) {
                if ($row['id'] === $calendarId) {
                    $name = $row['name'];
                    break;
                }
            }
        } catch (\Throwable) {
        }

        $connection->forceFill([
            'calendar_id' => $calendarId,
            'calendar_name' => $name,
            'delta_link' => null,
        ])->save();

        RenewMicrosoftCalendarSubscriptions::dispatch();
        SyncMicrosoftCalendarChanges::dispatch($connection->getKey());

        Notification::make()->title('Calendar saved')->success()->send();
    }

    public function disconnect(): void
    {
        $connection = $this->connection();
        if ($connection === null) {
            return;
        }

        $provider = app(MicrosoftCalendarProvider::class);
        if (filled($connection->subscription_id)) {
            $provider->deleteSubscription($connection, (string) $connection->subscription_id);
        }

        $connection->forceFill([
            'status' => CalendarConnectionStatus::Disconnected,
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'subscription_id' => null,
            'subscription_expires_at' => null,
            'subscription_client_state' => null,
            'delta_link' => null,
            'last_error' => null,
        ])->save();

        Notification::make()->title('Outlook disconnected')->success()->send();
    }

    protected function connection(): ?CalendarConnection
    {
        $user = auth()->user();
        if ($user === null) {
            return null;
        }

        return CalendarConnection::query()
            ->where('user_id', $user->getKey())
            ->where('provider', CalendarProvider::Microsoft)
            ->first();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }
}
