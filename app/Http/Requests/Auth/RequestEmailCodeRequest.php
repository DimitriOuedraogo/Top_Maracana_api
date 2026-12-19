<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RequestEmailCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->email)) {
            $this->merge(['email' => mb_strtolower(trim($this->email))]);
        }
    }

    public function rules(): array
    {
        return ['email' => 'required|string|email:rfc|max:255'];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'Saisis ton e-mail.',
            'email.email'    => 'Cet e-mail n\'est pas valide.',
            'email.max'      => 'Cet e-mail est trop long.',
        ];
    }
}
