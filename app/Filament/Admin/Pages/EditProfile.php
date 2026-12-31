<?php

namespace App\Filament\Admin\Pages;

use App\Models\OriginCountry;
use App\Models\User;
use App\Services\AdminHomepage;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;

use function Filament\Support\generate_icon_html;

class EditProfile extends BaseEditProfile
{
    public bool $changingPassword = false;

    public static function getLabel(): string
    {
        return 'Edit profile';
    }

    public static function userMenuLabel(): HtmlString
    {
        $user = auth()->user();
        $email = e($user instanceof User ? $user->email : '');
        $editIcon = generate_icon_html(
            Heroicon::PencilSquare,
            null,
            (new ComponentAttributeBag)->class(['shrink-0', 'text-gray-500', 'dark:text-gray-400']),
            IconSize::Small,
        );

        return new HtmlString(
            '<div class="min-w-0 text-start">'
            .'<div class="flex min-w-0 items-center justify-between gap-2">'
            .'<span class="truncate text-sm text-gray-700 dark:text-gray-200">'.e(self::getLabel()).'</span>'
            .($editIcon?->toHtml() ?? '')
            .'</div>'
            .'<div class="min-w-0 truncate text-sm text-gray-500 dark:text-gray-400">'.$email.'</div>'
            .'</div>'
        );
    }

    public function defaultForm(Schema $schema): Schema
    {
        return parent::defaultForm($schema)
            ->inlineLabel(false);
    }

    public function form(Schema $schema): Schema
    {
        $isCustomer = fn (): bool => auth()->user()?->hasRole('customer') ?? false;

        return $schema
            ->components([
                $this->getNameFormComponent()
                    ->label('First name'),

                Forms\Components\TextInput::make('surname')
                    ->maxLength(255)
                    ->label('Surname')
                    ->required(),

                $this->getEmailFormComponent(),

                Forms\Components\TextInput::make('phone')
                    ->tel()
                    ->maxLength(50)
                    ->label('Phone'),

                Forms\Components\Select::make('homepage_module')
                    ->label('Homepage')
                    ->helperText('Opened after login and when you click the logo.')
                    ->options(fn (): array => auth()->user()?->homepageModuleOptions() ?? ['' => 'Dashboard'])
                    ->native(false)
                    ->searchable()
                    ->placeholder('Dashboard')
                    ->visible(fn (): bool => ! (auth()->user()?->hasRole('customer') ?? false)),

                Actions::make([
                    Action::make('startChangingPassword')
                        ->label('Change password')
                        ->link()
                        ->visible(fn (): bool => ! $this->changingPassword)
                        ->action(function (): void {
                            $this->changingPassword = true;
                        }),
                    Action::make('cancelChangingPassword')
                        ->label('Cancel')
                        ->link()
                        ->color('gray')
                        ->visible(fn (): bool => $this->changingPassword)
                        ->action(function (): void {
                            $this->stopChangingPassword();
                        }),
                ]),

                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getCurrentPasswordFormComponent(),

                Section::make('Company')
                    ->description('Optional company details')
                    ->visible($isCustomer)
                    ->schema([
                        Forms\Components\TextInput::make('company_name')
                            ->maxLength(255)
                            ->label('Company name')
                            ->columnSpanFull(),

                        Forms\Components\Select::make('company_country')
                            ->label('Company country')
                            ->options(OriginCountry::options())
                            ->searchable()
                            ->preload()
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('company_address')
                            ->rows(3)
                            ->maxLength(2000)
                            ->label('Company address')
                            ->columnSpanFull(),

                        Forms\Components\Textarea::make('company_shipping_address')
                            ->rows(3)
                            ->maxLength(2000)
                            ->label('Company shipping address')
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('company_code')
                            ->maxLength(100)
                            ->label('Company code'),

                        Forms\Components\TextInput::make('company_vat')
                            ->maxLength(100)
                            ->label('Company VAT'),
                    ])
                    ->columns(2)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var User|null $user */
        $user = auth()->user();

        if (! $user?->hasRole('customer')) {
            $data['customer_level_id'] = null;
            foreach ([
                'company_name',
                'company_country',
                'company_address',
                'company_shipping_address',
                'company_code',
                'company_vat',
            ] as $field) {
                $data[$field] = null;
            }

            $homepage = AdminHomepage::normalize(
                isset($data['homepage_module']) ? (string) $data['homepage_module'] : null
            );

            if ($homepage !== null && $user !== null && ! $user->canAccessModule($homepage)) {
                $homepage = null;
            }

            $data['homepage_module'] = $homepage;
        } else {
            unset($data['homepage_module']);
        }

        return parent::mutateFormDataBeforeSave($data);
    }

    protected function getPasswordFormComponent(): Component
    {
        $component = parent::getPasswordFormComponent();

        if ($component instanceof TextInput) {
            $component
                ->visible(fn (): bool => $this->changingPassword)
                ->required(fn (): bool => $this->changingPassword);
        }

        return $component;
    }

    protected function getPasswordConfirmationFormComponent(): Component
    {
        $component = parent::getPasswordConfirmationFormComponent();

        if ($component instanceof TextInput) {
            $component
                ->visible(fn (): bool => $this->changingPassword)
                ->required(fn (): bool => $this->changingPassword);
        }

        return $component;
    }

    protected function getCurrentPasswordFormComponent(): Component
    {
        return parent::getCurrentPasswordFormComponent()
            ->visible(fn (Get $get): bool => $this->changingPassword
                || ($get('email') !== $this->getUser()->getAttributeValue('email')));
    }

    protected function afterSave(): void
    {
        $this->stopChangingPassword();
    }

    private function stopChangingPassword(): void
    {
        $this->changingPassword = false;
        $this->data['password'] = null;
        $this->data['passwordConfirmation'] = null;
        $this->data['currentPassword'] = null;
    }
}
