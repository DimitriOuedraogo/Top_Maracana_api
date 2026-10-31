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
            'current_pin' => 'required',
            'pin'         => ['required', new StrongPin()],
        ];
    }

    public function messages(): array
    {
        return [
            'current_pin.required' => 'Le code secret actuel est obligatoire.',
            'pin.required'         => 'Le nouveau code secret est obligatoire.',
        ];
    }
}
