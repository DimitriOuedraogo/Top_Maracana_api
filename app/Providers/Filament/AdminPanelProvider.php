<?php

namespace App\Providers\Filament;

use App\Http\Middleware\UseFrenchLocale;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use App\Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Tableau de bord admin (/admin) : e-mail + mot de passe ; Google Authenticator en plus si ADMIN_MFA=true.
 * Accès réservé aux comptes admin non bloqués (User::canAccessPanel), créés par php artisan admin:create.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        // Double authentification (Google Authenticator) : désactivée pour l'instant, à réactiver avant la production
        if (config('admin.mfa')) {
            $panel->multiFactorAuthentication([
                AppAuthentication::make()->recoverable()->brandName('Top Maracana'),
            ], isRequired: true);
        }

        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Maracana · Administration')
            ->brandLogo(fn () => view('filament.brand'))
            ->brandLogoHeight('2.4rem')
            ->favicon(asset('images/brand/favicon.png'))
            ->font('Roboto')
            ->darkMode(false)
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.theme-styles'))
            ->authGuard('web')
            ->login()
            ->profile(isSimple: false)
            // Couleurs de l'app mobile (le succès y est le vert principal)
            ->colors([
                'primary' => Color::hex('#1B7A3E'),
                'success' => Color::hex('#1B7A3E'),
                'danger'  => Color::hex('#EF4444'),
                'warning' => Color::hex('#F59E0B'),
                'info'    => Color::hex('#3B82F6'),
                'gray'    => Color::Gray,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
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
                UseFrenchLocale::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
