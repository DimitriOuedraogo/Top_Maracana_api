<?php

namespace App\Mail;

use App\Models\Competition;

/**
 * « Un Maracana attend ta validation » : envoyé à chaque admin qui valide les Maracanas.
 * Les informations sont figées à l'envoi : si le Maracana est retiré ou supprimé entre-temps,
 * l'e-mail part quand même et le lien montre son état actuel.
 */
class CompetitionSubmittedMail extends SimpleMail
{
    /** @var array<string, mixed> */
    public array $details;

    public function __construct(Competition $competition, public string $adminName)
    {
        $competition->loadMissing('organizer');
        $dueAt = $competition->reviewDueAt();

        $this->details = $d = [
            'name'        => $competition->name,
            'organizer'   => $competition->organizer?->name ?? '?',
            'phone'       => $competition->organizer?->phone,
            'location'    => $competition->location,
            'start_date'  => $competition->start_date?->format('d/m/Y'),
            'max_teams'   => $competition->max_teams,
            'due_at'      => $dueAt ? $dueAt->format('d/m') . ' à ' . $dueAt->format('H:i') : null,
            'submission'  => (int) $competition->submissions_count,
            'refused'     => $competition->rejections_count > 0, // renvoi après refus (un retrait ne compte pas)
            'last_refusal'=> $competition->rejections_count > 0
                ? Competition::rejectionLabel($competition->rejection_reason) . ($competition->rejection_message ? ' : ' . $competition->rejection_message : '')
                : null,
            'url'         => route('filament.admin.resources.competitions.view', ['record' => $competition->id]),
        ];

        parent::__construct([
            'subject' => ($d['refused'] ? 'Renvoi à valider' : 'Maracana à valider') . " : {$d['name']}",
            'title'   => $d['name'],
            'name'    => self::firstName($adminName),
            'lines'   => [match (true) {
                $d['refused']           => "Ce Maracana a été corrigé après un refus et renvoyé ({$d['submission']}e envoi).",
                $d['submission'] > 1    => 'Ce Maracana, retiré par son organisateur, a été renvoyé. Il attend ta validation.',
                default                 => 'Un nouveau Maracana attend ta validation.',
            }],
            'details' => array_filter([
                'Organisateur'   => $d['organizer'] . ($d['phone'] ? " · {$d['phone']}" : ''),
                'Lieu'           => $d['location'] ?? '—',
                'Début'          => $d['start_date'] ?? '—',
                'Équipes'        => (string) $d['max_teams'],
                'Dernier refus'  => $d['last_refusal'],
                'Répondre avant' => $d['due_at'],
            ], fn ($value) => $value !== null),
            'action'  => ['label' => 'Ouvrir le Maracana dans le tableau de bord', 'url' => $d['url']],
            'footer'  => 'Tu reçois cet e-mail car tu valides les Maracanas sur le tableau de bord Top Maracana.',
        ]);
    }
}
