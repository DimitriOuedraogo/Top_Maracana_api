<?php

namespace App\Notifications;

use App\Models\GameMatch;
use App\Models\Team;
use App\Notifications\Channels\AqilasChannel;
use App\Support\SmsText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * SMS au manager d'une équipe à propos d'un match, envoyé en file d'attente par AQILAS.
 * Les textes restent dans l'alphabet GSM-7 et sous 160 caractères : un seul SMS facturé.
 */
abstract class MatchSmsNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Une seule tentative : un SMS relancé serait payé deux fois */
    public int $tries = 1;

    protected const COMPETITION_MAX = 30;
    protected const TEAM_MAX = 20;
    protected const LOCATION_MAX = 30;

    public function __construct(
        public GameMatch $match
    ) {
    }

    public function via(object $notifiable): array
    {
        return [AqilasChannel::class];
    }

    abstract public function smsType(): string;

    /** Texte du SMS pour cette équipe */
    abstract protected function text(Team $team): string;

    public function toAqilas(object $notifiable): string
    {
        return SmsText::toGsm7($this->text($notifiable));
    }

    public function smsable(): GameMatch
    {
        return $this->match;
    }

    protected function teams(): string
    {
        $this->match->loadMissing(['homeTeam', 'awayTeam', 'competition']);

        return SmsText::shorten($this->match->homeTeam->name, self::TEAM_MAX) . ' vs ' . SmsText::shorten($this->match->awayTeam->name, self::TEAM_MAX);
    }

    protected function competitionName(): string
    {
        $this->match->loadMissing('competition');

        return SmsText::shorten($this->match->competition->name, self::COMPETITION_MAX);
    }

    /** « sam 21/11 à 16h00 » */
    protected static function when(GameMatch $match): string
    {
        return self::shortDay($match->match_date) . ' à ' . str_replace(':', 'h', substr((string) $match->match_time, 0, 5));
    }

    protected static function shortDay($date): string
    {
        $date = \Carbon\CarbonImmutable::parse($date);

        return ['dim', 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam'][$date->dayOfWeek] . ' ' . $date->format('d/m');
    }
}
