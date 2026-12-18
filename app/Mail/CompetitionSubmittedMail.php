<?php

namespace App\Mail;

use App\Models\Competition;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * « Un Maracana attend ta validation » : envoyé à chaque admin qui valide les Maracanas.
 * Les informations sont figées à l'envoi : si le Maracana est retiré ou supprimé entre-temps,
 * l'e-mail part quand même et le lien montre son état actuel.
 */
class CompetitionSubmittedMail extends Mailable implements ShouldQueue
{
    use Queueable;

    /** @var array<string, mixed> */
    public array $details;

    public function __construct(Competition $competition, public string $adminName)
    {
        $competition->loadMissing('organizer');
        $dueAt = $competition->reviewDueAt();

        $this->details = [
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

        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $prefix = $this->details['refused'] ? 'Renvoi à valider' : 'Maracana à valider';

        return new Envelope(subject: "$prefix : {$this->details['name']}");
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.competition-submitted',
            text: 'mail.competition-submitted-text',
        );
    }
}
