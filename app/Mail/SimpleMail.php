<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Modèle commun à tous les e-mails de Top Maracana : simple, court, droit au but.
 * Règles d'écriture : l'objet dit ce qui s'est passé ; « Salut Prénom, » puis la nouvelle ;
 * trois phrases courtes au plus ; les détails dans un encadré ; un seul bouton, seulement s'il marche partout
 * (pas de bouton « Ouvrir l'app » en v1 : la dernière phrase dit quoi faire dans l'app).
 *
 * Contenu ($letter) :
 *   subject  objet de l'e-mail
 *   title    titre en gras dans la carte
 *   name     prénom (« Salut Moussa, ») ou null
 *   lines    phrases courtes, une par paragraphe
 *   code     code à 6 chiffres affiché en grand (facultatif)
 *   details  [libellé => valeur] dans l'encadré (facultatif)
 *   tone     'default' ou 'danger' (titre en rouge : refus définitif, suppression…)
 *   action   ['label' => …, 'url' => …] (facultatif, admins seulement en v1)
 *   footer   pourquoi il reçoit cet e-mail
 */
class SimpleMail extends Mailable implements ShouldQueue
{
    use Queueable;

    /** @param array<string, mixed> $letter */
    public function __construct(public array $letter)
    {
        $this->letter += ['name' => null, 'lines' => [], 'code' => null, 'details' => [], 'tone' => 'default', 'action' => null, 'footer' => null];
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->letter['subject']);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.simple', text: 'mail.simple-text');
    }

    /** Prénom pour « Salut Moussa, » */
    public static function firstName(?string $name): ?string
    {
        $first = strtok(trim((string) $name), ' ');

        return $first === false || $first === '' ? null : $first;
    }
}
