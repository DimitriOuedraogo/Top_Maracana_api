<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Numéro de téléphone d'un pays autorisé (config/phone.php), sous n'importe quelle forme acceptée */
class ValidPhone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $error = is_scalar($value) ? PhoneNumber::parse((string) $value)['error'] : PhoneNumber::INVALID;

        if ($error === PhoneNumber::COUNTRY_NOT_ALLOWED) {
            $fail('Seuls les numéros de ces pays sont acceptés : ' . PhoneNumber::allowedCountryNames() . '.');
        } elseif ($error !== null) {
            $fail('Numéro de téléphone invalide. Exemple : 70 12 34 56.');
        }
    }
}
