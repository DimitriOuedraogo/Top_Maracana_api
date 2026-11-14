<?php

namespace App\Exceptions\Aqilas;

/**
 * Erreur renvoyée par AQILAS (ou AQILAS injoignable).
 * Les cas que l'app doit distinguer ont leur propre classe (crédit, Sender ID, numéro, authentification).
 */
class AqilasException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, public readonly ?array $response = null)
    {
        parent::__construct($message);
    }
}
