<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/**
 * Erreur d'API avec un code machine stable pour l'app :
 * { success: false, code, message, ...extra } (ex. attempts_left, retry_after).
 */
class ApiException extends \Exception
{
    public function __construct(
        string $message,
        int $status,
        public readonly string $errorCode,
        public readonly array $extra = []
    ) {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->getCode();
    }

    public function render(): JsonResponse
    {
        $headers = isset($this->extra['retry_after']) && $this->status() === 429 ? ['Retry-After' => $this->extra['retry_after']] : [];

        return response()->json(['success' => false, 'code' => $this->errorCode, 'message' => $this->getMessage(), ...$this->extra], $this->status(), $headers);
    }
}
