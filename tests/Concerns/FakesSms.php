<?php

namespace Tests\Concerns;

use App\Services\Sms\SmsSender;

/** Remplace le pilote SMS : les SMS sont gardés en mémoire au lieu d'être envoyés. */
trait FakesSms
{
    /** @var list<array{0: string, 1: string}> [numéro, texte] */
    protected array $sms = [];

    protected function fakeSms(): void
    {
        $this->sms = [];
        $this->app->instance(SmsSender::class, new class($this->sms) implements SmsSender {
            public function __construct(private array &$sent) {}

            public function send(string $to, string $text): void
            {
                $this->sent[] = [$to, $text];
            }
        });
    }

    /** Code à 6 chiffres du dernier SMS envoyé (à ce numéro si précisé) */
    protected function lastSmsCode(?string $to = null): string
    {
        $sms = array_values(array_filter($this->sms, fn ($s) => $to === null || $s[0] === $to));
        $this->assertNotEmpty($sms, 'Aucun SMS envoyé' . ($to ? " à $to" : ''));
        preg_match('/\b(\d{6})\b/', end($sms)[1], $m);

        return $m[1];
    }

    protected function assertSmsCount(int $count): void
    {
        $this->assertCount($count, $this->sms, 'Nombre de SMS envoyés');
    }
}
