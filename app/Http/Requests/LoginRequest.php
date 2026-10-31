<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email'        => 'required|email',
            'pin'          => 'required',
            'device_token' => 'nullable|string|max:255',
            'device_name'  => 'required|string|max:100',
        ];
    }

    public function messages(): array
    {
        return [
            'email.required'    => 'L\'email est obligatoire.',
            'email.email'       => 'Format d\'email invalide.',
            'pin.required'         => 'Le code secret est obligatoire.',
            'device_name.required' => 'Le nom du téléphone est obligatoire.',
            'device_name.max'      => 'Le nom du téléphone ne peut pas dépasser 100 caractères.',
        ];
    }
}