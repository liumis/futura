<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Auth\Login;
use App\Filament\Admin\Pages\AbsenceCalendar;
use App\Filament\Admin\Pages\Calendar;
use App\Filament\Admin\Pages\Charts;
use App\Filament\Admin\Pages\ContactsBoard;
use App\Filament\Admin\Pages\CustomizeMenu;
use App\Filament\Admin\Pages\EditProfile;
use App\Filament\Admin\Pages\Kanban;
use App\Filament\Admin\Pages\OpenInvoices;
use App\Filament\Admin\Pages\OrderCharts;
use App\Filament\Admin\Pages\ProjectsBoard;
use App\Filament\Admin\Pages\ReportsBankPayments;
use App\Filament\Admin\Pages\ReportsForecast;
use App\Filament\Admin\Pages\ReportsInvoicesChart;
use App\Filament\Admin\Pages\ReportsOrdersChart;
use App\Filament\Admin\Pages\ReportsStockChart;
use App\Http\Middleware\EnsureValidImpersonation;
use App\Models\User;
use App\Services\AdminHomepage;
use App\Services\AdminNavigation;
use App\Services\EmailTestMode;
use App\Services\Impersonation;
use App\Support\AdminBackLink;
use App\Support\PanelHosts;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use RuntimeException;

use function Filament\Support\generate_icon_html;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->default()
            ->id('admin');

        $panel = PanelHosts::applyAdmin($panel);

        return $panel
            ->homeUrl(fn (): string => AdminHomepage::urlFor(auth()->user()))
            ->profile(EditProfile::class)
            ->userMenuItems([
                'profile' => fn (Action $action): Action => $action
                    ->label(function (): HtmlString {
                        $user = auth()->user();
                        $email = e($user?->email ?? '');
                        $editIcon = generate_icon_html(
                            Heroicon::PencilSquare,
                            null,
                            (new ComponentAttributeBag)->class(['shrink-0', 'text-gray-500', 'dark:text-gray-400']),
                            IconSize::Small,
                        );

                        return new HtmlString(
                            '<div class="flex min-w-0 items-center justify-between gap-2 text-start">'
                            .'<span class="min-w-0 truncate text-sm text-gray-700 dark:text-gray-200">'
                            .$email
                            .'</span>'
                            .($editIcon?->toHtml() ?? '')
                            .'</div>'
                        );
                    })
                    ->icon(null)
                    ->extraAttributes([
                        'class' => 'fi-user-menu-profile',
                    ]),

                Action::make('impersonate')
                    ->label('Log in as…')
                    ->icon('heroicon-o-arrow-right-on-rectangle')
                    ->visible(function (): bool {
                        $user = auth()->user();

                        return $user instanceof User
                            && $user->isActive()
                            && $user->isAdmin()
                            && ! Impersonation::isImpersonating();
                    })
                    ->schema([
                        Select::make('user_id')
                            ->label('User')
                            ->options(fn (): array => Impersonation::targetOptions())
                            ->searchable()
                            ->required()
                            ->native(false),
                    ])
                    ->modalHeading('Log in as')
                    ->modalDescription('You will see and use the system as this person. The activity log records when you start and stop, and marks later actions with your administrator account.')
                    ->modalSubmitActionLabel('Log in as')
                    ->action(function (array $data) {
                        $user = User::query()->find($data['user_id'] ?? null);

                        if (! $user instanceof User) {
                            Notification::make()
                                ->title('Cannot log in as this user')
                                ->danger()
                                ->send();

                            return;
                        }

                        try {
                            Impersonation::start($user);
                        } catch (RuntimeException $exception) {
                            Notification::make()
                                ->title('Cannot log in as this user')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();

                            return;
                        }

                        return redirect()->to(AdminHomepage::urlFor($user));
                    })
                    ->sort(4),

                Action::make('stopImpersonation')
                    ->label(function (): string {
                        $admin = Impersonation::impersonator();

                        return 'Return to '.($admin instanceof User ? $admin->displayName() : 'your account');
                    })
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn (): bool => Impersonation::isImpersonating())
                    ->action(function () {
                        $admin = Impersonation::stop();

                        return redirect()->to(AdminHomepage::urlFor($admin));
                    })
                    ->sort(5),

                Action::make('customizeMenu')
                    ->label('Customize menu')
                    ->icon(Heroicon::OutlinedBars3BottomLeft)
                    ->url(fn (): string => CustomizeMenu::getUrl())
                    ->visible(fn (): bool => auth()->user()?->canCustomizeMenu() ?? false)
                    ->sort(10),

                'logout' => fn (Action $action): Action => $action
                    ->label(__('filament-panels::layout.actions.logout.label'))
                    ->icon(null),
            ])
            ->passwordReset()
            ->login(Login::class)
            ->brandName('futura textiles')
            ->brandLogo(asset('images/logo-futura-textiles.svg'))
            ->brandLogoHeight('1.35rem')
            ->favicon(asset('images/favicon-futura.svg'))
            ->colors([
                'primary' => Color::hex('#222222'),
                'warning' => Color::hex('#EB8027'),
                'danger' => Color::hex('#222222'),
            ])
            ->darkMode(false)
            ->maxContentWidth(Width::Full)
            ->sidebarWidth('15rem')
            ->sidebarFullyCollapsibleOnDesktop()
            // Static theme file (not Vite) so Laravel Cloud's npm build cannot replace it with a broken default bundle.
            // filemtime busts CDN/browser cache when public/css/filament-admin-theme.css changes.
            ->theme(asset('css/filament-admin-theme.css').'?v='.((string) @filemtime(public_path('css/filament-admin-theme.css')) ?: '1'))
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.components.darbai-fonts')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => '<script src="'.asset('js/login-signin-lock.js').'?v=3"></script>',
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_BEFORE,
                function (): HtmlString {
                    if (! Impersonation::isImpersonating()) {
                        return new HtmlString('');
                    }

                    $current = auth()->user();

                    return new HtmlString(view('filament.admin.components.impersonation-banner', [
                        'name' => $current instanceof User ? $current->displayName() : '',
                        'email' => $current instanceof User ? (string) $current->email : '',
                    ])->render());
                },
            )
            ->renderHook(
                PanelsRenderHook::TOPBAR_BEFORE,
                function (): HtmlString {
                    $message = EmailTestMode::bannerMessage();

                    return $message === null
                        ? new HtmlString('')
                        : new HtmlString(view('filament.admin.components.email-test-mode-banner', [
                            'message' => $message,
                        ])->render());
                },
            )
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                function (): HtmlString {
                    AdminBackLink::capture();

                    return new HtmlString('');
                },
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): HtmlString => new HtmlString(
                    view('filament.admin.components.topbar-back')->render()
                    .view('filament.admin.components.topbar-notifications')->render()
                ),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => '<link href="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.15/index.global.min.css" rel="stylesheet">',
                scopes: [Calendar::class, AbsenceCalendar::class],
            )
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): string => '<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.15/index.global.min.js"></script>',
                scopes: [Calendar::class, AbsenceCalendar::class],
            )
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): string => '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>'
                    .'<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-annotation@3.1.0/dist/chartjs-plugin-annotation.min.js"></script>',
                scopes: [Charts::class, OrderCharts::class, ReportsStockChart::class, ReportsOrdersChart::class, ReportsBankPayments::class, ReportsInvoicesChart::class, OpenInvoices::class, ReportsForecast::class],
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => '<script src="'.asset('js/cargo-order-picker.js').'?v=23"></script>'
                    .'<script src="'.asset('js/ss-double-click-cell-edit.js').'?v=5"></script>',
            )
            ->renderHook(
                PanelsRenderHook::SCRIPTS_AFTER,
                fn (): string => '<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.6/Sortable.min.js"></script>',
                scopes: [Kanban::class, ContactsBoard::class, ProjectsBoard::class, CustomizeMenu::class],
            )
            ->navigationGroups([
                NavigationGroup::make('Products and orders')->collapsed(),
                NavigationGroup::make('Stock')->collapsed(),
                NavigationGroup::make('Finances')->collapsed(),
                NavigationGroup::make('Reports')->collapsed(),
                NavigationGroup::make('Contacts')->collapsed(),
                NavigationGroup::make('Documents')->collapsed(),
                NavigationGroup::make('Tasks')->collapsed(),
                NavigationGroup::make('Employees & contracts')->collapsed(),
                NavigationGroup::make('System')->collapsed(),
                NavigationGroup::make('Financial options')->collapsed(),
            ])
            ->navigation(function (NavigationBuilder $builder): NavigationBuilder {
                return AdminNavigation::build($builder);
            })
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\\Filament\\Admin\\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\\Filament\\Admin\\Pages')
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\\Filament\\Admin\\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsureValidImpersonation::class,
            ]);
    }
}
