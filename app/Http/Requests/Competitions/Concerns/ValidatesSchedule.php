<?php

namespace App\Http\Requests\Competitions\Concerns;

use App\Models\Competition;
use App\Services\Scheduling\CompetitionFormat;

/**
 * Règles de format et de planification, partagées par la création et la modification de compétition.
 */
trait ValidatesSchedule
{
    protected function scheduleRules(bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';

        return [
            'max_teams'       => "$presence|integer|in:" . implode(',', CompetitionFormat::ALLOWED_TEAM_COUNTS),
            // Création par étapes : l'étape 1 n'a pas encore de planning
            'matches_per_day' => ($creating ? 'required_with:days,time_slots' : 'required') . '|integer|between:1,6',
            'knockout_matches_per_day' => $this->knockoutLimitRule(),
            'has_third_place' => $this->hasKnockout() ? 'sometimes|nullable|boolean' : 'sometimes|nullable',
            // Un créneau par match du jour au minimum
            'time_slots'      => ['sometimes', 'array', 'min:' . max(1, (int) $this->input('matches_per_day', 1))],
            // Calculée par le backend : acceptée pour les anciennes versions de l'app, puis ignorée
            'end_date'        => 'sometimes|nullable|date',
        ];
    }

    // L'app envoie la création et la modification en multipart : "true" et "false" arrivent en texte
    protected function prepareForValidation(): void
    {
        $value = filter_var($this->input('has_third_place'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($value !== null) {
            $this->merge(['has_third_place' => $value]);
        }
    }

    // Sans phase finale (4 équipes), la valeur reçue est ignorée
    private function knockoutLimitRule(): string
    {
        return $this->hasKnockout()
            ? 'sometimes|nullable|integer|between:1,' . max(1, (int) $this->input('matches_per_day'))
            : 'sometimes|nullable';
    }

    private function hasKnockout(): bool
    {
        $maxTeams = $this->input('max_teams')
            ?? ($this->route('id') ? Competition::whereKey($this->route('id'))->value('max_teams') : null);

        return CompetitionFormat::hasKnockout((int) $maxTeams);
    }

    protected function scheduleMessages(): array
    {
        return [
            'max_teams.in'            => 'Le nombre d\'équipes doit être 4, 8, 16 ou 32.',
            'matches_per_day.between' => 'Le nombre de matchs par jour doit être compris entre 1 et 6.',
            'knockout_matches_per_day.integer' => 'Le nombre de matchs par jour en phase finale doit être un nombre entier.',
            'knockout_matches_per_day.between' => 'Le nombre de matchs par jour en phase finale doit être compris entre 1 et :max.',
            'has_third_place.boolean' => 'La petite finale doit être activée (true) ou non (false).',
            'time_slots.min'          => 'Il faut au moins un créneau horaire par match du jour (:min créneaux).',
        ];
    }
}
