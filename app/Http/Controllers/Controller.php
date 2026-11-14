<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorResponse;
use Illuminate\Http\JsonResponse;

abstract class Controller
{
    /** Format unique des erreurs : { success: false, code, message } (voir ApiErrorResponse) */
    protected function handleException(\Throwable $e): JsonResponse
    {
        return ApiErrorResponse::from($e);
    }
}
