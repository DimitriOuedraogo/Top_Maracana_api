<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\SendSms;
use App\Models\SmsMessage;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Codes à 6 chiffres envoyés par SMS, avec les limites qui protègent le budget SMS :
 * plafond global par jour, demandes par IP, 3 SMS par numéro et par 24 h, 2 minutes entre deux SMS.
 */
class SmsCodeService
{
    public static function ttlMinutes(): int
    {
        return (int) config('sms.code_ttl_minutes');
    }

    public static function resendAfterSeconds(): int
    {
        return (int) config('sms.resend_after_seconds');
    }

    public static function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Contrôle les limites, enregistre la demande puis envoie un nouveau code.
     * Sans $storeCode (numéro sans compte), la demande est comptée mais rien n'est envoyé :
     * la réponse et les limites sont les mêmes que pour un numéro qui a un compte.
     *
     * @param Closure(string): void|null $storeCode enregistre le code (hashé) sur le compte
     * @throws ApiException 429 too_many_requests / sms_limit_reached, 503 sms_unavailable
     */
    public function send(string $phone, string $purpose, ?Closure $storeCode, ?string $userId = null): void
    {
        // Deux demandes simultanées pour le même numéro ne doivent pas passer toutes les deux
        DB::transaction(function () use ($phone, $purpose, $storeCode, $userId) {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["sms:$phone"]);
            }

            $this->ensureAllowed($phone);

            SmsMessage::create([
                'phone'   => $phone,
                'purpose' => $purpose,
                'status'  => $storeCode ? SmsMessage::SENT : SmsMessage::SKIPPED,
                'ip'      => request()?->ip(),
                'user_id' => $userId,
            ]);
        });

        if ($storeCode === null) {
            return;
        }

        $code = self::generateCode();
        $storeCode($code);

        SendSms::dispatch($phone, strtr(config('sms.message'), [':code' => $code, ':minutes' => self::ttlMinutes()]))->afterCommit();
    }

    private function ensureAllowed(string $phone): void
    {
        $now = now();

        // Plafond global : protège le budget même en cas d'attaque sur de nombreux numéros
        $sentToday = SmsMessage::where('status', SmsMessage::SENT)->where('created_at', '>=', $now->copy()->startOfDay())->count();
        if ($sentToday >= (int) config('sms.daily_limit')) {
            if (Cache::add('sms-daily-limit-alert:' . $now->toDateString(), true, $now->copy()->endOfDay())) {
                Log::critical('Plafond global de SMS atteint : plus aucun SMS envoyé aujourd\'hui.', ['limit' => config('sms.daily_limit')]);
            }
            throw new ApiException('Envoi de SMS momentanément indisponible. Réessayez plus tard.', 503, 'sms_unavailable');
        }

        if ($ip = request()?->ip()) {
            $this->ensureUnderLimit(
                SmsMessage::where('ip', $ip),
                (int) config('sms.per_ip_per_hour'),
                3600,
                fn (int $retryAfter) => new ApiException("Trop de demandes de code depuis cette connexion. Réessayez dans $retryAfter secondes.", 429, 'too_many_requests', ['retry_after' => $retryAfter])
            );
        }

        $this->ensureUnderLimit(
            SmsMessage::where('phone', $phone),
            (int) config('sms.per_phone_per_day'),
            86400,
            fn (int $retryAfter) => new ApiException('Nombre maximum de SMS atteint pour ce numéro (' . config('sms.per_phone_per_day') . ' par 24 h). Réessayez plus tard.', 429, 'sms_limit_reached', ['retry_after' => $retryAfter])
        );

        $last = SmsMessage::where('phone', $phone)->latest('id')->value('created_at');
        if ($last !== null) {
            $retryAfter = self::resendAfterSeconds() - (int) floor(Carbon::parse($last)->diffInSeconds($now));
            if ($retryAfter > 0) {
                throw new ApiException("Patientez $retryAfter secondes avant de demander un nouveau code.", 429, 'too_many_requests', ['retry_after' => $retryAfter]);
            }
        }
    }

    /** Au plus $max demandes sur $window secondes glissantes ; retry_after = moment où la plus ancienne sort de la fenêtre */
    private function ensureUnderLimit($query, int $max, int $window, Closure $exception): void
    {
        $recent = (clone $query)->where('created_at', '>', now()->subSeconds($window));
        $count = (clone $recent)->count();

        if ($count < $max) {
            return;
        }

        // Une nouvelle demande redevient possible quand assez de demandes sont sorties de la fenêtre
        $releasing = Carbon::parse((clone $recent)->orderBy('created_at')->offset($count - $max)->value('created_at'))->addSeconds($window);

        throw $exception(max(1, (int) ceil(now()->diffInSeconds($releasing))));
    }
}
