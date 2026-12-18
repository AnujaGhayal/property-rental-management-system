<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * One Filament panel serves all four roles. Navigation, dashboards, queries and actions are role-scoped
 * and every resource is additionally protected by a Laravel policy (see app/Policies).
 */
class PortalPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('portal')
            ->path('portal')
            ->brandName(config('app.name'))
            ->login(Login::class) // replaced by the OTP login
            ->colors(['primary' => Color::Teal])
            ->font('Inter')
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups(['Approvals', 'Properties', 'Rentals', 'Payments', 'People', 'Administration', 'Reports', 'Account'])
            ->userMenuItems([
                \Filament\Actions\Action::make('my-profile')->label('My profile')->icon('heroicon-o-user-circle')->url(fn () => \App\Filament\Pages\MyProfile::getUrl()),
                // one entry per OTHER role this person holds (e.g. a landlord who also rents)
                ...array_map(fn (\App\Enums\Role $r) => \Filament\Actions\Action::make('switch-'.$r->value)->label('Switch to '.$r->getLabel())->icon('heroicon-o-arrows-right-left')
                    ->visible(fn () => (bool) auth()->user()?->holdsRole($r) && auth()->user()->primaryRole() !== $r)
                    ->url(fn () => route('role.switch', $r->value))->postToUrl(), \App\Enums\Role::cases()),
            ])
            ->renderHook(\Filament\View\PanelsRenderHook::USER_MENU_BEFORE, fn () => auth()->check() ? view('filament.role-switcher', ['user' => auth()->user()]) : '')
            ->renderHook(\Filament\View\PanelsRenderHook::USER_MENU_BEFORE, fn () => auth()->check() && config('prms.show_notifications') ? view('filament.notification-bell', ['count' => \App\Filament\Resources\NotificationLogs\NotificationLogResource::unreadCount(), 'url' => \App\Filament\Resources\NotificationLogs\NotificationLogResource::getUrl()]) : '')
            ->renderHook(\Filament\View\PanelsRenderHook::USER_MENU_PROFILE_AFTER, fn () => auth()->user() ? view('filament.user-menu-identity', ['user' => auth()->user()]) : '')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
