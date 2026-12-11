<?php

namespace App\Filament\Admin\Pages;

use App\Enums\NotificationType;
use App\Services\InAppNotificationPreferences;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use UnitEnum;

class NotificationSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $navigationLabel = 'In-app notifications';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'In-app notifications';

    protected static ?string $slug = 'notification-settings';

    protected string $view = 'filament.admin.pages.notification-settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $fill = [];
        $map = InAppNotificationPreferences::roleDefaultsMap();

        foreach (InAppNotificationPreferences::configurableRoles() as $role) {
            foreach (NotificationType::cases() as $type) {
                $fill['role_'.$role->id.'_'.$type->value] = (bool) ($map[(int) $role->id][$type->value] ?? false);
            }
        }

        $this->getSchema('form')?->fill($fill);
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];

        foreach (InAppNotificationPreferences::configurableRoles() as $role) {
            $sections[] = Section::make(ucfirst($role->name))
                ->description('Default in-app alerts for this role. Users can override per account.')
                ->schema(
                    collect(NotificationType::cases())
                        ->map(fn (NotificationType $type): Toggle => Toggle::make('role_'.$role->id.'_'.$type->value)
                            ->label($type->label())
                            ->inline(false)
                            ->default(false))
                        ->all()
                )
                ->columns(3)
                ->compact();
        }

        return $schema
            ->statePath('data')
            ->components($sections);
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
        $state = $this->getSchema('form')?->getState() ?? [];
        $matrix = [];

        foreach (InAppNotificationPreferences::configurableRoles() as $role) {
            foreach (NotificationType::cases() as $type) {
                $matrix[(int) $role->id][$type->value] = (bool) ($state['role_'.$role->id.'_'.$type->value] ?? false);
            }
        }

        InAppNotificationPreferences::syncRoleDefaults($matrix);

        Notification::make()
            ->title('Notification defaults saved')
            ->success()
            ->send();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }
}
