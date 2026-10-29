<?php

namespace App\Http\Requests\Matches;

use Illuminate\Foundation\Http\FormRequest;

class AddCardRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'player_id' => 'required|uuid|exists:players,id',
            'card_type' => 'required|in:yellow,red',
            'minute'    => 'required|integer|min:1|max:120',
        ];
    }

    public function messages(): array
    {
        return [
            'player_id.required' => 'Le joueur est obligatoire.',
            'player_id.uuid'     => 'Le joueur est invalide.',
            'player_id.exists'   => 'Ce joueur n\'existe pas.',
            'card_type.required' => 'Le type de carton est obligatoire.',
            'card_type.in'       => 'Le carton doit être yellow ou red.',
            'minute.required'    => 'La minute est obligatoire.',
            'minute.integer'     => 'La minute doit être un nombre entier.',
            'minute.min'         => 'La minute doit être au moins 1.',
            'minute.max'         => 'La minute ne peut pas dépasser 120.',
        ];
    }
}