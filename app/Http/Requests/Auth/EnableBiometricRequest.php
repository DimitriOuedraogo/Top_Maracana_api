<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/** Activer l'empreinte sur ce téléphone (le code secret arrive dans l'en-tête X-Confirm-Pin) */
class EnableBiometricRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'device_token' => 'nullable|string|max:255',
            'device_name'  => 'required|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'device_name.required' => 'Le nom du téléphone est obligatoire.',
        ];
    }
}
