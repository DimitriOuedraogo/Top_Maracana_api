<?php

namespace App\Http\Requests\Matches;

use Illuminate\Foundation\Http\FormRequest;

class StoreMatchEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type'      => 'required|in:goal,yellow_card,red_card',
            'player_id' => 'nullable|uuid|exists:players,id',
            'team_id'   => 'nullable|uuid|exists:teams,id',
            'minute'    => 'nullable|integer|min:1|max:200',
            'own_goal'  => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'type.required'    => 'Le type d\'événement est obligatoire.',
            'type.in'          => 'Le type d\'événement doit être goal, yellow_card ou red_card.',
            'player_id.uuid'   => 'Le joueur est invalide.',
            'player_id.exists' => 'Ce joueur n\'existe pas.',
            'team_id.uuid'     => 'L\'équipe est invalide.',
            'team_id.exists'   => 'Cette équipe n\'existe pas.',
            'minute.integer'   => 'La minute doit être un nombre entier.',
            'minute.min'       => 'La minute doit être au moins 1.',
            'minute.max'       => 'La minute ne peut pas dépasser 200.',
            'own_goal.boolean' => 'Le champ « contre son camp » doit être vrai ou faux.',
        ];
    }
}
