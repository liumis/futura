<?php

namespace App\Filament\Admin\Pages;

use App\Enums\SystemEmailType;
use App\Models\SystemSetting;
use App\Services\SystemMail;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use UnitEnum;

class OtherSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'Other';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Other';

    protected string $view = 'filament.admin.pages.other-settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $settings = SystemSetting::instance();
        $toggles = $settings->emailToggles();

        $fill = [
            'email_test_mode' => $settings->email_test_mode,
            'default_from_email' => $settings->default_from_email,
            'default_from_name' => $settings->default_from_name,
            'low_stock_alert_limit' => $settings->low_stock_alert_limit,
        ];

        foreach (SystemEmailType::cases() as $type) {
            $fill['email_toggle_'.$type->value] = (bool) ($toggles[$type->value] ?? true);
        }

        $this->form->fill($fill);
    }

    public function form(Schema $schema): Schema
    {
        $emailSections = [];

        foreach (collect(SystemEmailType::cases())->groupBy(fn (SystemEmailType $type): string => $type->group()) as $group => $types) {
            $emailSections[] = Section::make($group)
                ->schema(
                    $types->map(fn (SystemEmailType $type): Toggle => Toggle::make('email_toggle_'.$type->value)
                        ->label($type->label())
                        ->inline(false)
                        ->default(true))->all()
                )
                ->columns(1)
                ->compact();
        }

        return $schema
            ->statePath('data')
            ->components([
                Section::make('Global email')
                    ->schema([
                        Toggle::make('email_test_mode')
                            ->label('Email test mode')
                            ->helperText('When enabled, no emails are sent anywhere in the system. Use only for testing.'),

                        TextInput::make('default_from_email')
                            ->label('Default from email')
                            ->email()
                            ->maxLength(255)
                            ->helperText('Used when a mailer has no more specific From address (shipping provider / template overrides still win).'),

                        TextInput::make('default_from_name')
                            ->label('Default from name')
                            ->maxLength(255),
                    ]),

                Section::make('Email types (on/off)')
                    ->description('Turn individual system emails on or off. Test mode still blocks everything.')
                    ->schema($emailSections),

                Section::make('Stock alerts')
                    ->schema([
                        TextInput::make('low_stock_alert_limit')
                            ->label('Low stock alert limit')
                            ->helperText('Products appear in Reports → Low stock when current stock (size × quantity, in meters) is below this value.')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.001)
                            ->suffix('m'),
                    ]),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save')
                ->color('primary')
                ->action('save'),
        ];
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $settings = SystemSetting::instance();

        $toggles = [];
        foreach (SystemEmailType::cases() as $type) {
            $toggles[$type->value] = (bool) ($state['email_toggle_'.$type->value] ?? true);
        }

        $settings->update([
            'email_test_mode' => (bool) ($state['email_test_mode'] ?? false),
            'default_from_email' => filled($state['default_from_email'] ?? null)
                ? trim((string) $state['default_from_email'])
                : null,
            'default_from_name' => filled($state['default_from_name'] ?? null)
                ? trim((string) $state['default_from_name'])
                : null,
            'email_toggles' => $toggles,
            'low_stock_alert_limit' => max(0, (float) ($state['low_stock_alert_limit'] ?? 0)),
        ]);

        SystemMail::clearCache();

        Notification::make()
            ->title('Settings saved')
            ->success()
            ->send();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }
}
