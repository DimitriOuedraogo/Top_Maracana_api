<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPhone;
use Illuminate\Foundation\Http\FormRequest;

class VerifyDeviceRequest extends FormRequest
{
    use ValidatesPhone;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->phoneRules() + [
            'code'        => 'required|string|size:6',
            'device_name' => 'required|string|max:100',
        ];
    }

    public function messages(): array
    {
        return $this->phoneMessages() + [
            'code.required' => 'Le code est obligatoire.',
            'code.size'     => 'Le code doit contenir exactement 6 caractères.',
            'device_name.required' => 'Le nom du téléphone est obligatoire.',
            'device_name.max'      => 'Le nom du téléphone ne peut pas dépasser 100 caractères.',
        ];
    }
}
