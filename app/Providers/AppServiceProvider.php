<?php

namespace App\Providers;

use App\Services\Sms\AqilasSmsSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\SmsSender;
use App\Support\PhoneNumber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Pilote SMS choisi dans le .env (SMS_DRIVER) : log (rien n'est envoyé) ou aqilas
        $this->app->bind(SmsSender::class, fn ($app) => match (config('sms.driver')) {
            'log'    => new LogSmsSender(),
            'aqilas' => $app->make(AqilasSmsSender::class),
            default => throw new \InvalidArgumentException('Pilote SMS inconnu : ' . config('sms.driver')),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Icônes maison de l'app (resources/svg/maracana, copiées de assets/icons/maracana) : « mrc-maracana », « mrc-ui-nav-accueil »…
        $this->callAfterResolving(\BladeUI\Icons\Factory::class, fn (\BladeUI\Icons\Factory $icons) =>
            $icons->add('maracana', ['path' => resource_path('svg/maracana'), 'prefix' => 'mrc']));

        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // Les listeners de app/Listeners sont découverts automatiquement par Laravel :
        // ne pas les ré-enregistrer ici avec Event::listen, sinon ils s'exécutent deux fois.

        $this->configureAuthRateLimits();

        // Tous les identifiants sont des UUID : un identifiant mal formé ne correspond à aucune route
        // (404 not_found) au lieu d'atteindre PostgreSQL (500). « my » n'est donc jamais pris pour un {id}.
        Route::pattern('id', self::UUID);
        Route::pattern('eventId', self::UUID);
    }

    private const UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    /**
     * Limites des routes d'authentification, par numéro visé et par adresse IP
     * (contre la force brute des codes à 6 chiffres). Les SMS ont en plus leurs propres limites (SmsCodeService).
     */
    private function configureAuthRateLimits(): void
    {
        $phone = fn (Request $request) => PhoneNumber::normalize((string) $request->input('phone')) ?? mb_substr(trim((string) $request->input('phone')), 0, 30);

        // Connexion
        RateLimiter::for('auth-login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:' . $phone($request) . '|' . $request->ip()),
            Limit::perMinute(30)->by('login-ip:' . $request->ip()),
        ]);

        // Saisie d'un code : vérification du numéro, code de réinitialisation, nouveau code secret
        RateLimiter::for('auth-code', fn (Request $request) => [
            Limit::perMinute(5)->by('code:' . $phone($request)),
            Limit::perMinute(30)->by('code-ip:' . $request->ip()),
        ]);

        // Routes qui peuvent envoyer un SMS : inscription, renvoi du code, code oublié (délai, 3 par jour… : SmsCodeService)
        RateLimiter::for('auth-sms', fn (Request $request) => Limit::perMinute(10)->by('sms-ip:' . $request->ip()));

        // Connexion par empreinte (jeton d'appareil)
        RateLimiter::for('auth-biometric', fn (Request $request) => Limit::perMinute(10)->by('biometric-ip:' . $request->ip()));

        // Routes connectées qui vérifient un code secret ou un code SMS : par compte
        $account = fn (Request $request) => (string) (auth('api')->id() ?? $request->ip());
        RateLimiter::for('auth-secure', fn (Request $request) => Limit::perMinute(5)->by('secure:' . $account($request)));
        RateLimiter::for('auth-secure-sms', fn (Request $request) => Limit::perMinute(5)->by('secure-sms:' . $account($request)));
        RateLimiter::for('auth-email', fn (Request $request) => Limit::perMinute(10)->by('email:' . $account($request)));
    }
}
