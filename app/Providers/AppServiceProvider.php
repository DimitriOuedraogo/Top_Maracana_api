<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // Les listeners de app/Listeners sont découverts automatiquement par Laravel :
        // ne pas les ré-enregistrer ici avec Event::listen, sinon ils s'exécutent deux fois.

        $this->configureAuthRateLimits();
    }

    /**
     * Limites des routes d'authentification, par e-mail visé et par adresse IP
     * (contre la force brute des codes à 6 chiffres et l'envoi massif d'e-mails).
     */
    private function configureAuthRateLimits(): void
    {
        $email = fn (Request $request) => mb_strtolower(trim((string) $request->input('email')));

        // Connexion (envoie aussi un code si le compte n'est pas vérifié)
        RateLimiter::for('auth-login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:' . $email($request) . '|' . $request->ip()),
            Limit::perMinute(30)->by('login-ip:' . $request->ip()),
        ]);

        // Saisie d'un code : vérification d'e-mail, code de réinitialisation, nouveau mot de passe
        RateLimiter::for('auth-code', fn (Request $request) => [
            Limit::perMinute(5)->by('code:' . $email($request)),
            Limit::perMinute(30)->by('code-ip:' . $request->ip()),
        ]);

        // Envoi d'un e-mail : inscription, renvoi du code, mot de passe oublié
        RateLimiter::for('auth-mail', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('mail:' . $email($request)),
            Limit::perMinute(10)->by('mail-ip:' . $request->ip()),
        ]);

        // Connexion par empreinte (jeton d'appareil)
        RateLimiter::for('auth-biometric', fn (Request $request) => Limit::perMinute(10)->by('biometric-ip:' . $request->ip()));

        // Routes connectées qui vérifient un mot de passe ou un code e-mail : par compte
        $account = fn (Request $request) => (string) (auth('api')->id() ?? $request->ip());
        RateLimiter::for('auth-secure', fn (Request $request) => Limit::perMinute(5)->by('secure:' . $account($request)));
        RateLimiter::for('auth-secure-mail', fn (Request $request) => Limit::perMinutes(10, 3)->by('secure-mail:' . $account($request)));
    }
}
