<?php

namespace App\Console\Commands;

use App\Jobs\NotifyMatchReminder;
use App\Models\GameMatch;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Rappels avant le match, à lancer régulièrement (planifiée toutes les 5 minutes, voir routes/console.php).
 * Un rappel de la veille manqué n'est pas rattrapé le jour du match : « demain » serait faux.
 */
class SendMatchReminders extends Command
{
    private const DAY_BEFORE_HOUR = 18;
    private const SOON_HOURS = 2;

    private const SENT_COLUMNS = [
        NotifyMatchReminder::DAY_BEFORE => 'reminder_day_sent_at',
        NotifyMatchReminder::SOON       => 'reminder_soon_sent_at',
    ];

    protected $signature = 'matches:send-reminders';

    protected $description = 'Envoie les rappels de match (la veille à 18h, puis 2 h avant le coup d\'envoi)';

    public function handle(): int
    {
        $now = CarbonImmutable::now(config('matches.timezone'));
        $sent = 0;

        $matches = GameMatch::where('status', 'scheduled')
            ->whereHas('competition', fn ($q) => $q->where('status', 'ongoing')->whereNull('suspended_at'))
            ->whereNotNull(['home_team_id', 'away_team_id', 'match_time'])
            ->whereBetween('match_date', [$now->toDateString(), $now->addDay()->toDateString()])
            ->get();

        foreach ($matches as $match) {
            $kind = $this->dueReminder($match, $now);

            if ($kind !== null && $this->claim($match, $kind)) {
                NotifyMatchReminder::dispatch($match->id, $kind);
                $sent++;
            }
        }

        $this->info("$sent rappel(s) envoyé(s).");

        return self::SUCCESS;
    }

    private function dueReminder(GameMatch $match, CarbonImmutable $now): ?string
    {
        $kickoff = $match->kickoff();

        if ($now->greaterThanOrEqualTo($kickoff)) {
            return null;
        }

        $kind = $now->greaterThanOrEqualTo($kickoff->subHours(self::SOON_HOURS))
            ? NotifyMatchReminder::SOON
            : ($this->isEveningBefore($kickoff, $now) ? NotifyMatchReminder::DAY_BEFORE : null);

        return $kind !== null && $match->{self::SENT_COLUMNS[$kind]} === null ? $kind : null;
    }

    private function isEveningBefore(CarbonImmutable $kickoff, CarbonImmutable $now): bool
    {
        return $now->isSameDay($kickoff->subDay()) && $now->hour >= self::DAY_BEFORE_HOUR;
    }

    /** Marque l'envoi en base avant de le lancer : deux exécutions simultanées ne peuvent pas l'envoyer deux fois. */
    private function claim(GameMatch $match, string $kind): bool
    {
        $column = self::SENT_COLUMNS[$kind];

        return GameMatch::whereKey($match->id)->whereNull($column)->update([$column => now()]) === 1;
    }
}
