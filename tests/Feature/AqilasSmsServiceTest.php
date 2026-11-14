<?php

namespace Tests\Feature;

use App\Exceptions\Aqilas\AqilasAuthenticationException;
use App\Exceptions\Aqilas\AqilasException;
use App\Exceptions\Aqilas\InsufficientCreditException;
use App\Exceptions\Aqilas\InvalidRecipientException;
use App\Exceptions\Aqilas\InvalidSenderIdException;
use App\Services\AqilasSmsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Client AQILAS : toutes les requêtes sont simulées (Http::fake), aucun vrai SMS ne part.
 */
class AqilasSmsServiceTest extends TestCase
{
    private const BASE = 'https://www.aqilas.com/api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config(['services.aqilas' => [
            'token' => 'jeton-de-test', 'base_url' => self::BASE, 'sender_id' => 'MARACANA', 'timeout' => 15, 'credit_alert_threshold' => 5000,
        ]]);
    }

    private function aqilas(): AqilasSmsService
    {
        return app(AqilasSmsService::class);
    }

    private function assertThrowsAqilas(string $class, string $messagePart, callable $call): void
    {
        try {
            $call();
            $this->fail("$class attendue");
        } catch (AqilasException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertStringContainsString($messagePart, $e->getMessage());
        }
    }

    public function test_credit(): void
    {
        Http::fake([self::BASE . '/credit' => Http::response(['success' => true, 'credit' => 12800, 'currency' => 'XOF'])]);

        $this->assertSame(['credit' => 12800.0, 'currency' => 'XOF'], $this->aqilas()->getCredit());

        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && $r->url() === self::BASE . '/credit'
            && $r->header('X-AUTH-TOKEN') === ['jeton-de-test']);
    }

    public function test_envoi_numeros_normalises_et_programmation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-28 10:00:00'));
        Http::fake([self::BASE . '/sms' => Http::response(['success' => true, 'message' => 'SMS ENVOYÉS', 'bulk_id' => 'bulk-1', 'cost' => 50, 'currency' => 'XOF'])]);

        $sent = $this->aqilas()->send(['70000000', '+226 76 00 00 00'], 'Bonjour, ceci est un test', CarbonImmutable::parse('2026-01-29 13:45:00'));

        $this->assertSame(['bulk_id' => 'bulk-1', 'cost' => 50.0, 'currency' => 'XOF'], array_intersect_key($sent, array_flip(['bulk_id', 'cost', 'currency'])));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === self::BASE . '/sms' && $r->data() === [
            'from' => 'MARACANA', 'text' => 'Bonjour, ceci est un test', 'to' => ['+22670000000', '+22676000000'], 'send_at' => '13:45 29012026',
        ]);
    }

    public function test_refus_avant_tout_appel(): void
    {
        Http::fake();

        $this->assertThrowsAqilas(InvalidRecipientException::class, '12345', fn () => $this->aqilas()->send(['12345'], 'Bonjour'));
        $this->assertThrowsAqilas(InvalidRecipientException::class, '+33612345678', fn () => $this->aqilas()->send(['+33612345678'], 'Bonjour'));

        $this->assertThrows(fn () => $this->aqilas()->send(['70000000'], 'Bon'), \InvalidArgumentException::class);
        $this->assertThrows(fn () => $this->aqilas()->send(['70000000'], 'Bonjour', now()->subMinute()), \InvalidArgumentException::class);

        config(['services.aqilas.token' => null]);
        $this->assertThrowsAqilas(AqilasAuthenticationException::class, 'AQILAS_API_TOKEN', fn () => $this->aqilas()->getCredit());

        config(['services.aqilas.token' => 'jeton-de-test', 'services.aqilas.sender_id' => '']);
        $this->assertThrowsAqilas(InvalidSenderIdException::class, 'AQILAS_SENDER_ID', fn () => $this->aqilas()->send(['70000000'], 'Bonjour'));

        Http::assertNothingSent();
    }

    public function test_erreurs_aqilas_en_exceptions_metier(): void
    {
        Http::fake([self::BASE . '/sms' => Http::sequence()
            ->push(['success' => false, 'message' => 'Credit insuffisant!'], 400)
            ->push(['success' => false, 'message' => 'Mot clé invalide'], 404)
            ->push(['success' => false, 'message' => 'Contact +22670000000 invalide !'], 400)
            ->push(['message' => 'Unauthorized'], 401)
            ->push(['success' => false, 'message' => 'Verifier vos données (contacts, senderid,message)'], 400),
        ]);

        $send = fn () => $this->aqilas()->send(['70000000'], 'Bonjour');
        $this->assertThrowsAqilas(InsufficientCreditException::class, 'crédit insuffisant', $send);
        $this->assertThrowsAqilas(InvalidSenderIdException::class, 'Sender ID refusé', $send);
        $this->assertThrowsAqilas(InvalidRecipientException::class, 'numéro refusé', $send);
        $this->assertThrowsAqilas(AqilasAuthenticationException::class, 'authentification refusée', $send);
        $this->assertThrowsAqilas(AqilasException::class, 'Verifier vos données', $send);
    }

    public function test_un_envoi_n_est_jamais_retente_une_lecture_oui(): void
    {
        Http::fake([
            self::BASE . '/sms'    => Http::response('Erreur serveur', 500),
            self::BASE . '/credit' => Http::sequence()->push('Erreur', 503)->push('Erreur', 500)->push(['success' => true, 'credit' => 900, 'currency' => 'XOF']),
        ]);

        $this->assertThrowsAqilas(AqilasException::class, 'Erreur serveur', fn () => $this->aqilas()->send(['70000000'], 'Bonjour'));
        Http::assertSentCount(1); // un seul POST : pas de second SMS payé

        $this->assertSame(900.0, $this->aqilas()->getCredit()['credit']);
        Http::assertSentCount(4); // 1 POST + 3 GET (2 erreurs serveur puis succès)
    }

    public function test_sms_personnalises_statut_et_sender_id(): void
    {
        Http::fake([
            self::BASE . '/bulksms'          => Http::response(['success' => true, 'bulk_id' => 'bulk-2', 'cost' => 50, 'currency' => 'XOF']),
            self::BASE . '/sms/bulk-2'       => Http::response([
                ['id' => '90c1', 'to' => '+22679989738', 'updated_at' => '2026-01-29 08:52:10', 'send_at' => '2026-01-29 08:52:10', 'status' => 'DELIVERY_SUCCESS'],
                ['id' => '660e', 'to' => '+22660140954', 'updated_at' => null, 'send_at' => '2026-01-29 08:52:10', 'status' => 'PENDING'],
            ]),
            self::BASE . '/sms/inconnu'      => Http::response('Not found', 404),
            self::BASE . '/senderid/create'  => Http::sequence()
                ->push(['success' => true, 'message' => 'Mot clé ajouté avec succès ! Validation en cours...'])
                ->push(['success' => false, 'message' => 'Sender ID dejà utilisé !'], 400),
        ]);

        $this->assertSame('bulk-2', $this->aqilas()->sendPersonalized([
            ['to' => '79989738', 'text' => 'Bonjour Moussa, votre match est à 16h.'],
            ['to' => '+22660140954', 'text' => 'Bonjour Aïcha, votre match est à 17h.'],
        ])['bulk_id']);
        Http::assertSent(fn (Request $r) => $r->url() === self::BASE . '/bulksms' && $r['messages'][0] === ['to' => '+22679989738', 'text' => 'Bonjour Moussa, votre match est à 16h.']);

        $this->assertSame(['DELIVERY_SUCCESS', 'PENDING'], array_column($this->aqilas()->getStatus('bulk-2'), 'status'));
        $this->assertThrowsAqilas(AqilasException::class, 'Not found', fn () => $this->aqilas()->getStatus('inconnu'));

        $this->assertSame('Mot clé ajouté avec succès ! Validation en cours...', $this->aqilas()->createSenderId('MARACANA'));
        $this->assertThrowsAqilas(InvalidSenderIdException::class, 'dejà utilisé', fn () => $this->aqilas()->createSenderId('MARACANA'));
        $this->assertThrowsAqilas(InvalidSenderIdException::class, 'entre 3 et 11', fn () => $this->aqilas()->createSenderId('MARACANA2026X'));
    }
}
