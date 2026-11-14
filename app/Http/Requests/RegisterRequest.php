<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesPhone;
use App\Rules\StrongPin;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    use ValidatesPhone;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->phoneRules(unique: true) + [
            'name' => 'required|string|max:255',
            'pin'  => ['required', new StrongPin()],
            'role' => 'sometimes|in:organizer,team_manager',
        ];
    }

    public function messages(): array
    {
        return $this->phoneMessages() + [
            'name.required' => 'Le nom est obligatoire.',
            'pin.required'  => 'Le code secret est obligatoire.',
        ];
    }
}
