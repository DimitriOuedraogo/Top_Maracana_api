<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class StoreDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'password'    => 'required|string',
            'device_name' => 'required|string|max:100',
        ];
    }

    public function messages(): array
    {
        return [
            'password.required'    => 'Le mot de passe est obligatoire.',
            'device_name.required' => 'Le nom de l\'appareil est obligatoire.',
            'device_name.max'      => 'Le nom de l\'appareil ne peut pas dépasser 100 caractères.',
        ];
    }
}
