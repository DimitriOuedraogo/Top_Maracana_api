<?php

namespace App\Http\Requests\Competitions;

use App\Http\Requests\Competitions\Concerns\ValidatesPrizes;
use App\Http\Requests\Competitions\Concerns\ValidatesSchedule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCompetitionRequest extends FormRequest
{
    use ValidatesPrizes, ValidatesSchedule;

    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'name'              => 'required|string|max:255',
            'location'          => 'required|string|max:255',
            'start_date'        => 'required|date|after_or_equal:today',
            'players_per_team'  => 'required|integer|min:1',
            'registration_fee'  => 'sometimes|numeric|min:0',
            'age_min'           => 'sometimes|integer|min:0',
            'age_max'           => 'sometimes|integer|gt:age_min',
            'poster_image'      => 'sometimes|image|mimes:jpeg,png,jpg|max:2048',
            'days'              => 'sometimes|array',
            'days.*'            => 'integer|between:0,6',
            'time_slots.*.start_time' => 'required_with:time_slots|date_format:H:i',
            'time_slots.*.end_time'   => 'required_with:time_slots|date_format:H:i|after:time_slots.*.start_time',
        ] + $this->scheduleRules(creating: true) + $this->prizeRules();
    }

    public function messages(): array
    {
        return $this->scheduleMessages() + $this->prizeMessages();
    }
}
