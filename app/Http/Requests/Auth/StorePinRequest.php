<?php

namespace App\Http\Requests\Auth;

use App\Rules\StrongPin;
use Illuminate\Foundation\Http\FormRequest;

class StorePinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'pin'      => ['required', new StrongPin()],
            'password' => 'required|string',
        ];
    }

    public function messages(): array
    {
        return [
            'pin.required'      => 'Le code secret est obligatoire.',
            'password.required' => 'Le mot de passe est obligatoire.',
        ];
    }
}
