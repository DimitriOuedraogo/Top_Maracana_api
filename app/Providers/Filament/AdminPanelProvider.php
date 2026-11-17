<?php

namespace App\Providers\Filament;

use App\Http\Middleware\UseFrenchLocale;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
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
            ->brandName('Top Maracana · Admin')
            ->authGuard('web')
            ->login()
            ->profile(isSimple: false)
            ->colors([
                'primary' => Color::Green,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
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
                UseFrenchLocale::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
