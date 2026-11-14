<?php

namespace App\Services;

use App\Exceptions\Aqilas\AqilasAuthenticationException;
use App\Exceptions\Aqilas\AqilasException;
use App\Exceptions\Aqilas\InsufficientCreditException;
use App\Exceptions\Aqilas\InvalidRecipientException;
use App\Exceptions\Aqilas\InvalidSenderIdException;
use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * Client de l'API AQILAS (SMS). Configuration : config/services.php (aqilas), token dans le .env.
 *
 * Les lectures (crédit, statut) sont réessayées en cas de coupure ou d'erreur serveur.
 * Les envois ne le sont JAMAIS : si AQILAS a reçu la demande mais que la réponse s'est perdue,
 * une nouvelle tentative enverrait (et ferait payer) un second SMS.
 */
class AqilasSmsService
{
    private const READ_RETRIES = 3;
    private const READ_RETRY_DELAY_MS = 300;

    /** @return array{credit: float, currency: string} */
    public function getCredit(): array
    {
        $response = $this->read(fn (PendingRequest $http) => $http->get('/credit'));

        return ['credit' => (float) $response->json('credit'), 'currency' => (string) $response->json('currency', 'XOF')];
    }

    /**
     * Même texte à un ou plusieurs destinataires.
     *
     * @param list<string> $to numéros sous toute forme acceptée (70000000, +22670000000…)
     * @param CarbonInterface|null $sendAt envoi programmé (date future)
     * @return array{bulk_id: string, cost: float|null, currency: string|null, response: array}
     */
    public function send(array $to, string $text, ?CarbonInterface $sendAt = null): array
    {
        $body = [
            'from' => $this->senderId(),
            'text' => $this->checkText($text),
            'to'   => array_map(fn ($phone) => $this->normalizePhone((string) $phone), array_values($to)),
        ];

        if ($sendAt !== null) {
            $body['send_at'] = self::formatSendAt($sendAt);
        }

        return $this->sent($this->write(fn (PendingRequest $http) => $http->post('/sms', $body)));
    }

    /**
     * Un texte différent par destinataire.
     *
     * @param list<array{to: string, text: string}> $messages
     * @return array{bulk_id: string, cost: float|null, currency: string|null, response: array}
     */
    public function sendPersonalized(array $messages): array
    {
        $body = [
            'from'     => $this->senderId(),
            'messages' => array_map(fn (array $m) => [
                'to'   => $this->normalizePhone((string) ($m['to'] ?? '')),
                'text' => $this->checkText((string) ($m['text'] ?? '')),
            ], array_values($messages)),
        ];

        return $this->sent($this->write(fn (PendingRequest $http) => $http->post('/bulksms', $body)));
    }

    /**
     * Statut de chaque destinataire d'un envoi.
     *
     * @return list<array{id: ?string, to: string, status: string, updated_at: ?string, send_at: ?string}>
     */
    public function getStatus(string $bulkId): array
    {
        $response = $this->read(fn (PendingRequest $http) => $http->get('/sms/' . rawurlencode($bulkId)));

        return array_map(fn (array $row) => [
            'id'         => $row['id'] ?? null,
            'to'         => (string) ($row['to'] ?? ''),
            'status'     => (string) ($row['status'] ?? 'UNKNOWN'),
            'updated_at' => $row['updated_at'] ?? null,
            'send_at'    => $row['send_at'] ?? null,
        ], (array) $response->json());
    }

    /** Demande un Sender ID (validation manuelle par AQILAS ensuite) */
    public function createSenderId(string $senderId): string
    {
        $senderId = trim($senderId);
        if (mb_strlen($senderId) < 3 || mb_strlen($senderId) > 11) {
            throw new InvalidSenderIdException('Le Sender ID doit contenir entre 3 et 11 caractères.');
        }

        $response = $this->write(fn (PendingRequest $http) => $http->post('/senderid/create', ['senderid' => $senderId]));

        return (string) $response->json('message', 'Sender ID demandé, validation en cours.');
    }

    /** « 13:45 29012026 », à l'heure des matchs (Ouagadougou) */
    public static function formatSendAt(CarbonInterface $sendAt): string
    {
        if (!$sendAt->isFuture()) {
            throw new \InvalidArgumentException('Un envoi programmé doit avoir une date future.');
        }

        return $sendAt->copy()->setTimezone(config('matches.timezone'))->format('H:i dmY');
    }

    // ── Requêtes ──────────────────────────────────────────────

    private function http(): PendingRequest
    {
        $token = config('services.aqilas.token');
        if (blank($token)) {
            throw new AqilasAuthenticationException('Token AQILAS absent : renseignez AQILAS_API_TOKEN dans le .env.');
        }

        return \Illuminate\Support\Facades\Http::baseUrl(rtrim((string) config('services.aqilas.base_url'), '/'))
            ->withHeaders(['X-AUTH-TOKEN' => $token])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout((int) config('services.aqilas.timeout', 15));
    }

    /** Lecture : réessayée en cas de coupure ou d'erreur 5xx */
    private function read(callable $request): Response
    {
        $http = $this->http()->retry(
            self::READ_RETRIES,
            self::READ_RETRY_DELAY_MS,
            fn (\Throwable $e) => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()),
            throw: false
        );

        return $this->checked(fn () => $request($http));
    }

    /** Écriture (envoi, création) : une seule tentative */
    private function write(callable $request): Response
    {
        return $this->checked(fn () => $request($this->http()));
    }

    private function checked(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new AqilasException('AQILAS injoignable : ' . $e->getMessage());
        }

        if ($response->failed() || $response->json('success') === false) {
            throw $this->error($response);
        }

        return $response;
    }

    /** Erreur AQILAS → exception métier, d'après le statut HTTP et le message */
    private function error(Response $response): AqilasException
    {
        $status = $response->status();
        $json = is_array($response->json()) ? $response->json() : null;
        $message = (string) ($json['message'] ?? $json['error'] ?? trim($response->body()) ?: "Erreur AQILAS ($status)");
        $key = Str::lower(Str::ascii($message));

        return match (true) {
            in_array($status, [401, 403], true)                       => new AqilasAuthenticationException("AQILAS : authentification refusée ($message).", $status, $json),
            str_contains($key, 'credit insuffisant')                   => new InsufficientCreditException("AQILAS : crédit insuffisant ($message).", $status, $json),
            str_contains($key, 'mot cle') || str_contains($key, 'sender id') => new InvalidSenderIdException("AQILAS : Sender ID refusé ($message).", $status, $json),
            str_contains($key, 'contact') && str_contains($key, 'invalide') => new InvalidRecipientException("AQILAS : numéro refusé ($message).", $status, $json),
            default                                                   => new AqilasException("AQILAS : $message", $status, $json),
        };
    }

    private function sent(Response $response): array
    {
        return [
            'bulk_id'  => (string) $response->json('bulk_id'),
            'cost'     => $response->json('cost') !== null ? (float) $response->json('cost') : null,
            'currency' => $response->json('currency'),
            'response' => (array) $response->json(),
        ];
    }

    // ── Données ───────────────────────────────────────────────

    private function senderId(): string
    {
        $senderId = config('services.aqilas.sender_id');
        if (blank($senderId)) {
            throw new InvalidSenderIdException('Sender ID absent : renseignez AQILAS_SENDER_ID dans le .env (une fois validé par AQILAS).');
        }

        return (string) $senderId;
    }

    /** « 70000000 » → « +22670000000 » ; numéro invalide ou hors pays autorisés refusé avant tout envoi */
    private function normalizePhone(string $phone): string
    {
        return PhoneNumber::normalize($phone)
            ?? throw new InvalidRecipientException("Numéro invalide ou hors des pays autorisés : $phone");
    }

    private function checkText(string $text): string
    {
        if (mb_strlen(trim($text)) < 4) {
            throw new \InvalidArgumentException('Le texte d\'un SMS doit contenir au moins 4 caractères.');
        }

        return $text;
    }
}
