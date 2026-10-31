<?php

namespace App\Http\Requests;

use App\Rules\StrongPin;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|unique:users,email',
            'pin'      => ['required', new StrongPin()],
            'role'     => 'sometimes|in:organizer,team_manager',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'      => 'Le nom est obligatoire.',
            'email.required'     => 'L\'email est obligatoire.',
            'email.unique'       => 'Cet email est déjà utilisé.',
            'pin.required'       => 'Le code secret est obligatoire.',
        ];
    }
}