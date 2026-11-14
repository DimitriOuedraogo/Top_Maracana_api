<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPhone;
use Illuminate\Foundation\Http\FormRequest;

class ResendVerificationRequest extends FormRequest
{
    use ValidatesPhone;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->phoneRules();
    }

    public function messages(): array
    {
        return $this->phoneMessages();
    }
}
