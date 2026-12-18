<?php

namespace App\Http\Requests\Competitions;

use App\Http\Requests\Competitions\Concerns\ValidatesPrizes;
use App\Http\Requests\Competitions\Concerns\ValidatesSchedule;
use App\Services\Scheduling\CompetitionFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * PUT /competitions/{id}/steps/{step} : tous les champs d'une étape du formulaire (remplacement complet).
 * 1 : infos ; 2 : planning ; 3 : récompenses (1er et 2e prix obligatoires).
 */
class SaveCompetitionStepRequest extends FormRequest
{
    use ValidatesSchedule;
    use ValidatesPrizes {
        after as prizeChecks;
    }

    /** Champs enregistrés par chaque étape */
    public const FIELDS = [
        1 => ['name', 'location', 'start_date', 'max_teams', 'players_per_team', 'registration_fee', 'age_min', 'age_max'],
        2 => ['days', 'matches_per_day', 'time_slots', 'knockout_matches_per_day', 'has_third_place'],
        3 => ['prizes', 'prize_notes'],
    ];

    public function authorize(): bool { return true; }

    public function step(): int
    {
        return (int) $this->route('step');
    }

    public function rules(): array
    {
        return match ($this->step()) {
            1 => [
                'name'             => 'required|string|max:255',
                'location'         => 'required|string|max:255',
                'start_date'       => 'required|date|after_or_equal:today',
                'max_teams'        => 'required|integer|in:' . implode(',', CompetitionFormat::ALLOWED_TEAM_COUNTS),
                'players_per_team' => 'required|integer|min:1',
                'registration_fee' => 'nullable|numeric|min:0',
                'age_min'          => 'nullable|integer|min:0',
                'age_max'          => 'nullable|integer|gt:age_min',
            ],
            2 => [
                'days'                    => 'required|array|min:1',
                'days.*'                  => 'integer|between:0,6|distinct',
                'time_slots'              => ['required', 'array', 'min:' . max(1, (int) $this->input('matches_per_day', 1))],
                'time_slots.*.start_time' => 'required|date_format:H:i',
                'time_slots.*.end_time'   => 'required|date_format:H:i|after:time_slots.*.start_time',
            ] + array_diff_key($this->scheduleRules(creating: false), array_flip(['max_teams', 'end_date'])),
            3 => ['prizes' => 'required|array|min:1'] + $this->prizeRules(),
            default => [],
        };
    }

    public function messages(): array
    {
        return $this->scheduleMessages() + $this->prizeMessages() + [
            'days.required'     => 'Choisissez au moins un jour de match.',
            'days.min'          => 'Choisissez au moins un jour de match.',
            'time_slots.required' => 'Ajoutez les créneaux horaires des matchs.',
            'prizes.required'   => 'Les récompenses du 1er et du 2e sont obligatoires.',
        ];
    }

    public function after(): array
    {
        if ($this->step() !== 3) {
            return [];
        }

        return [
            ...$this->prizeChecks(),
            function (Validator $validator) {
                $ranks = collect($this->input('prizes'))->filter(fn ($prize) => is_array($prize) && ($prize['type'] ?? null) === 'rank')
                    ->pluck('rank')->map(fn ($rank) => (int) $rank);

                if (is_array($this->input('prizes')) && (!$ranks->contains(1) || !$ranks->contains(2))) {
                    $validator->errors()->add('prizes', 'Les récompenses du 1er et du 2e sont obligatoires.');
                }
            },
        ];
    }

    /** Seulement les champs de l'étape ; un champ facultatif absent est remis à vide */
    public function stepData(): array
    {
        $validated = $this->validated();
        $data = [];

        foreach (self::FIELDS[$this->step()] as $field) {
            $data[$field] = $validated[$field] ?? null;
        }

        return $data;
    }
}
