<?php

namespace App\Http\Requests\Concerns;

use App\Rules\ValidPhone;
use App\Support\PhoneNumber;

/**
 * Champ phone des routes d'authentification : normalisé au format E.164 avant la validation,
 * pour que l'unicité et les recherches se fassent toujours sur la même forme.
 */
trait ValidatesPhone
{
    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');

        if (is_scalar($phone) && ($normalized = PhoneNumber::normalize((string) $phone))) {
            $this->merge(['phone' => $normalized]);
        }
    }

    protected function phoneRules(bool $unique = false): array
    {
        return ['phone' => array_values(array_filter(['required', new ValidPhone(), $unique ? 'unique:users,phone' : null]))];
    }

    protected function phoneMessages(): array
    {
        return [
            'phone.required' => 'Le numéro de téléphone est obligatoire.',
            'phone.unique'   => 'Ce numéro est déjà utilisé.',
        ];
    }
}
