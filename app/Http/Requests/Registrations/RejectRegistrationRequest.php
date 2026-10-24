<?php

namespace App\Http\Requests\Registrations;

use App\Models\Registration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RejectRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // TODO: compatibilité avec les anciennes versions de l'app, qui refusent sans corps
        // (refus accepté avec reason = null). À retirer quand toutes les apps envoient un motif.
        // Seul un corps réellement vide est concerné : un corps illisible (JSON invalide,
        // encodage incorrect) est validé normalement et donne 422, au lieu d'un refus sans motif.
        if ($this->isEmptyBody()) {
            return [];
        }

        return [
            'reason'  => ['required', 'string', Rule::in(array_keys(Registration::REJECTION_REASONS))],
            'message' => ['nullable', 'string', 'max:500', 'required_if:reason,other'],
        ];
    }

    private function isEmptyBody(): bool
    {
        return !$this->hasAny(['reason', 'message'])
            && in_array(trim($this->getContent()), ['', '{}', '[]', 'null'], true);
    }

    public function messages(): array
    {
        return [
            'reason.required'     => 'Le motif du refus est obligatoire.',
            'reason.in'           => 'Le motif du refus est invalide.',
            'message.max'         => 'Les précisions ne doivent pas dépasser 500 caractères.',
            'message.required_if' => 'Précisez le motif du refus.',
        ];
    }
}
