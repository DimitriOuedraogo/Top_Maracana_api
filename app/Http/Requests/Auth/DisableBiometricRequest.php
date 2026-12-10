<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/** Retirer l'empreinte de ce téléphone */
class DisableBiometricRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'device_token' => 'required|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'device_token.required' => 'Le jeton de l\'appareil est obligatoire.',
        ];
    }
}
