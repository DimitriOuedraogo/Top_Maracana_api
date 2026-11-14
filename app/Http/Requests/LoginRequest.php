<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPhone;
use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    use ValidatesPhone;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->phoneRules() + [
            'pin'          => 'required',
            'device_token' => 'nullable|string|max:255',
            'device_name'  => 'required|string|max:100',
        ];
    }

    public function messages(): array
    {
        return $this->phoneMessages() + [
            'pin.required'         => 'Le code secret est obligatoire.',
            'device_name.required' => 'Le nom du téléphone est obligatoire.',
            'device_name.max'      => 'Le nom du téléphone ne peut pas dépasser 100 caractères.',
        ];
    }
}
