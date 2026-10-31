<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Code secret de 4 chiffres, ni chiffres identiques (0000, 1111…) ni suite
 * croissante ou décroissante (1234, 4321, 6789…).
 */
class StrongPin implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $pin = (string) $value;

        if (!preg_match('/^\d{4}$/', $pin)) {
            $fail('Le code secret doit contenir exactement 4 chiffres.');
            return;
        }

        if (self::isWeak($pin)) {
            $fail('Ce code secret est trop facile à deviner : évitez les chiffres identiques et les suites (1234, 4321…).');
        }
    }

    public static function isWeak(string $pin): bool
    {
        $digits = array_map('intval', str_split($pin));
        $steps = [$digits[1] - $digits[0], $digits[2] - $digits[1], $digits[3] - $digits[2]];

        return $steps === [0, 0, 0] || $steps === [1, 1, 1] || $steps === [-1, -1, -1];
    }
}
