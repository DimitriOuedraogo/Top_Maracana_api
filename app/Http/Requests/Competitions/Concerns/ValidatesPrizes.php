<?php

namespace App\Http\Requests\Competitions\Concerns;

use App\Support\PrizeDescription;
use Illuminate\Validation\Validator;

/**
 * Règles des récompenses structurées, partagées par la création et la modification de compétition.
 */
trait ValidatesPrizes
{
    protected function prizeRules(): array
    {
        return [
            'prizes'          => 'nullable|array|max:10',
            'prizes.*'        => 'array',
            'prizes.*.type'   => 'required|string|in:' . implode(',', PrizeDescription::TYPES),
            'prizes.*.rank'   => 'nullable|required_if:prizes.*.type,rank|prohibited_unless:prizes.*.type,rank|integer|between:1,3',
            'prizes.*.amount' => 'nullable|integer|min:0',
            'prizes.*.item'   => 'nullable|string|max:' . PrizeDescription::ITEM_MAX_LENGTH,
            'prize_notes'     => 'nullable|string|max:500',
            // Ancienne app : converti en prizes / prize_notes par CompetitionService
            'prize_description' => 'sometimes|nullable|string',
        ];
    }

    protected function prizeMessages(): array
    {
        return [
            'prizes.max'                      => 'Une compétition ne peut pas avoir plus de 10 récompenses.',
            'prizes.*.type.required'          => 'Le type de récompense est obligatoire.',
            'prizes.*.type.in'                => 'Le type de récompense doit être rank, top_scorer, best_player ou best_goalkeeper.',
            'prizes.*.rank.required_if'       => 'Le rang est obligatoire pour une récompense de classement.',
            'prizes.*.rank.prohibited_unless' => 'Le rang ne s\'applique qu\'aux récompenses de classement.',
            'prizes.*.rank.between'           => 'Le rang doit être 1, 2 ou 3.',
            'prizes.*.rank.integer'           => 'Le rang doit être 1, 2 ou 3.',
            'prizes.*.amount.integer'         => 'Le montant doit être un nombre entier de FCFA.',
            'prizes.*.amount.min'             => 'Le montant ne peut pas être négatif.',
            'prizes.*.item.max'               => 'Le lot ne peut pas dépasser 100 caractères.',
            'prize_notes.max'                 => 'Les informations complémentaires ne peuvent pas dépasser 500 caractères.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $prizes = $this->input('prizes');
                if (!is_array($prizes)) {
                    return;
                }

                $seen = [];

                foreach ($prizes as $index => $prize) {
                    if (!is_array($prize) || !in_array($prize['type'] ?? null, PrizeDescription::TYPES, true)) {
                        continue;
                    }

                    $position = is_int($index) ? $index + 1 : $index;
                    $item = trim((string) ($prize['item'] ?? ''));

                    if (($prize['amount'] ?? null) === null && $item === '') {
                        $validator->errors()->add(
                            "prizes.$index",
                            "La récompense n°$position doit avoir un montant ou un lot."
                        );
                    }

                    if ($prize['type'] === 'rank') {
                        if (!isset($prize['rank'])) {
                            continue; // déjà signalé par required_if
                        }
                        $key = 'rank:' . $prize['rank'];
                        $message = 'Le rang ' . $prize['rank'] . ' est attribué plusieurs fois.';
                    } else {
                        $key = $prize['type'];
                        $message = 'Il ne peut y avoir qu\'une seule récompense « '
                            . PrizeDescription::INDIVIDUAL_LABELS[$prize['type']] . ' ».';
                    }

                    if (isset($seen[$key])) {
                        $validator->errors()->add("prizes.$index", $message);
                    }
                    $seen[$key] = true;
                }
            },
        ];
    }
}
