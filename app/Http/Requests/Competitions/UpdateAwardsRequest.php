<?php

namespace App\Http\Requests\Competitions;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAwardsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'best_player_id'     => 'nullable|required_without:best_goalkeeper_id|uuid|exists:players,id',
            'best_goalkeeper_id' => 'nullable|required_without:best_player_id|uuid|exists:players,id',
        ];
    }

    public function messages(): array
    {
        return [
            'best_player_id.required_without'     => 'Indiquez le meilleur joueur et / ou le meilleur gardien.',
            'best_goalkeeper_id.required_without' => 'Indiquez le meilleur joueur et / ou le meilleur gardien.',
            'best_player_id.uuid'                 => 'Le meilleur joueur est invalide.',
            'best_player_id.exists'               => 'Ce joueur n\'existe pas.',
            'best_goalkeeper_id.uuid'             => 'Le meilleur gardien est invalide.',
            'best_goalkeeper_id.exists'           => 'Ce joueur n\'existe pas.',
        ];
    }
}
