<?php

namespace App\Http\Requests\Matches;

use Illuminate\Foundation\Http\FormRequest;

class SubmitMatchResultRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'home_score'        => 'required|integer|min:0|max:99',
            'away_score'        => 'required|integer|min:0|max:99',
            'goals'             => 'present|array',
            'goals.*.team_id'   => 'nullable|uuid|exists:teams,id',
            'goals.*.player_id' => 'nullable|uuid|exists:players,id',
            'goals.*.own_goal'  => 'sometimes|boolean',
            'goals.*.minute'    => 'nullable|integer|min:1|max:200',
            'cards'             => 'sometimes|array',
            'cards.*.player_id' => 'required|uuid|exists:players,id',
            'cards.*.type'      => 'required|in:yellow_card,red_card',
            'cards.*.minute'    => 'nullable|integer|min:1|max:200',
            'home_penalty'      => 'nullable|integer|min:0|required_with:away_penalty',
            'away_penalty'      => 'nullable|integer|min:0|required_with:home_penalty',
        ];
    }

    public function messages(): array
    {
        return [
            'home_score.required'        => 'Le score de l\'équipe à domicile est obligatoire.',
            'away_score.required'        => 'Le score de l\'équipe à l\'extérieur est obligatoire.',
            'home_score.integer'         => 'Le score doit être un nombre entier.',
            'away_score.integer'         => 'Le score doit être un nombre entier.',
            'home_score.min'             => 'Le score ne peut pas être négatif.',
            'away_score.min'             => 'Le score ne peut pas être négatif.',
            'home_score.max'             => 'Le score ne peut pas dépasser 99.',
            'away_score.max'             => 'Le score ne peut pas dépasser 99.',
            'goals.present'              => 'La liste des buts est obligatoire (vide pour un 0 – 0).',
            'goals.array'                => 'La liste des buts est invalide.',
            'goals.*.team_id.uuid'       => 'L\'équipe d\'un but est invalide.',
            'goals.*.team_id.exists'     => 'L\'équipe d\'un but n\'existe pas.',
            'goals.*.player_id.uuid'     => 'Le buteur est invalide.',
            'goals.*.player_id.exists'   => 'Le buteur n\'existe pas.',
            'goals.*.own_goal.boolean'   => 'Le champ « contre son camp » doit être vrai ou faux.',
            'cards.array'                => 'La liste des cartons est invalide.',
            'cards.*.player_id.required' => 'Indiquez le joueur sanctionné.',
            'cards.*.player_id.uuid'     => 'Le joueur sanctionné est invalide.',
            'cards.*.player_id.exists'   => 'Le joueur sanctionné n\'existe pas.',
            'cards.*.type.required'      => 'Le type de carton est obligatoire.',
            'cards.*.type.in'            => 'Le type de carton doit être yellow_card ou red_card.',
            '*.*.minute.integer'         => 'La minute doit être un nombre entier.',
            '*.*.minute.min'             => 'La minute doit être au moins 1.',
            '*.*.minute.max'             => 'La minute ne peut pas dépasser 200.',
            'home_penalty.required_with' => 'Indiquez les tirs au but des deux équipes.',
            'away_penalty.required_with' => 'Indiquez les tirs au but des deux équipes.',
            '*_penalty.integer'          => 'Les scores des tirs au but doivent être des nombres entiers.',
            '*_penalty.min'              => 'Les scores des tirs au but ne peuvent pas être négatifs.',
        ];
    }
}
