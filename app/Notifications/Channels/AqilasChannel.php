<?php

namespace App\Notifications\Channels;

use App\Services\Sms\AqilasDelivery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;

/**
 * Canal de notification « SMS par AQILAS ».
 *
 * La notification fournit toAqilas($notifiable) (texte du SMS) et, si elle le souhaite,
 * smsable() (match concerné, pour la trace) ; le destinataire donne son numéro par
 * routeNotificationForAqilas(). Exemple : $team->notify(new ConvocationMatch($match)).
 */
class AqilasChannel
{
    public function __construct(
        private AqilasDelivery $delivery
    ) {
    }

    public function send(object $notifiable, Notification $notification): void
    {
        $to = $notifiable->routeNotificationFor('aqilas', $notification);
        if (blank($to)) {
            return; // destinataire sans numéro
        }

        $smsable = method_exists($notification, 'smsable') ? $notification->smsable() : null;

        $this->delivery->deliver(
            $to,
            $notification->toAqilas($notifiable),
            method_exists($notification, 'smsType') ? $notification->smsType() : 'notification',
            $smsable ?? ($notifiable instanceof Model ? $notifiable : null)
        );
    }
}
