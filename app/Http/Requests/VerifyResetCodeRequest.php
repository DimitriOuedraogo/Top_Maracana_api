<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPhone;
use Illuminate\Foundation\Http\FormRequest;

class VerifyResetCodeRequest extends FormRequest
{
    use ValidatesPhone;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->phoneRules() + [
            'code' => 'required|string|size:6',
        ];
    }

    public function messages(): array
    {
        return $this->phoneMessages() + [
            'code.required' => 'Le code est obligatoire.',
            'code.size'     => 'Le code doit contenir exactement 6 caractères.',
        ];
    }
}
