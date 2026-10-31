<?php

namespace App\Http\Requests\Auth;

use App\Rules\StrongPin;
use Illuminate\Foundation\Http\FormRequest;

class ResetPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => 'required|string|size:6',
            'pin'  => ['required', new StrongPin()],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Le code reçu par e-mail est obligatoire.',
            'code.size'     => 'Le code reçu par e-mail contient 6 chiffres.',
            'pin.required'  => 'Le nouveau code secret est obligatoire.',
        ];
    }
}
