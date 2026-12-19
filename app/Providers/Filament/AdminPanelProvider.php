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
    private const PRIMARY = [
        50 => '#E8F5EE', 100 => '#CDEBD8', 200 => '#A7DDB9', 300 => '#6FC690', 400 => '#3DBE6E',
        500 => '#2A9D5A', 600 => '#1B7A3E', 700 => '#145C2E', 800 => '#12472A', 900 => '#12301F', 950 => '#0B1F14',
    ];

    private const NEUTRALS = [
        50 => '#FDF7F4', 100 => '#F7F1ED', 200 => '#EDE5E0', 300 => '#DDD4CE', 400 => '#A8A29D',
        500 => '#6B7280', 600 => '#4B5563', 700 => '#3A3631', 800 => '#2B2722', 900 => '#1E1B16', 950 => '#080607',
    ];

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
            // Satoshi : copie téléchargée depuis fontshare.com (public/fonts/satoshi, @font-face dans theme-styles)
            ->font('Satoshi', provider: \Filament\FontProviders\LocalFontProvider::class)
            // Système (par défaut), Clair ou Sombre, comme dans l'app : choix dans le menu du profil
            ->darkMode(true)
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.theme-styles'))
            ->authGuard('web')
            ->login()
            ->profile(isSimple: false)
            // Design system v2 : vert de marque (600 en clair, 500 en sombre) et neutres chauds pour « gray »
            // (fond crème / noir chaud = 50 / 950, cartes blanches / gris-brun = blanc / 900, bordures = 200 / 800)
            ->colors([
                'primary' => self::PRIMARY,
                'success' => self::PRIMARY,
                'danger'  => Color::hex('#EF4444'),
                'warning' => Color::hex('#F59E0B'),
                'info'    => Color::hex('#3B82F6'),
                'gray'    => self::NEUTRALS,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters')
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
