<?php

namespace App\Services\Admin;

use App\Jobs\SendAqilasSms;
use App\Jobs\SendSms;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchResult;
use App\Models\Registration;
use App\Models\User;
use App\Services\FcmService;
use App\Services\GroupStandings;
use App\Services\KnockoutService;
use App\Services\NotificationService;
use App\Services\Scheduling\SchedulePlanner;
use App\Support\FrenchDate;
use App\Support\MatchPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Décisions sur les tournois et les matchs (tableau de bord admin ; la reprogrammation est aussi ouverte
 * à l'organisateur). Chaque décision est tracée (admin_actions) et les personnes concernées sont prévenues.
 */
class CompetitionOperations
{
    public function __construct(
        private AdminActionService $audit,
        private NotificationService $notifications,
        private FcmService $fcm,
        private KnockoutService $knockout,
        private GroupStandings $standings
    ) {
    }

    // ── Maracana ──────────────────────────────────────────────

    /** Inscriptions, matchs et réglages bloqués (422 competition_suspended) ; reste visible avec un badge */
    public function suspendCompetition(User $admin, Competition $competition, string $reason): void
    {
        if ($competition->isSuspended()) {
            throw ValidationException::withMessages(['reason' => 'Ce Maracana est déjà suspendu.']);
        }

        $this->audit->record($admin, 'competition_suspended', $competition, ['reason' => $reason], function () use ($competition, $reason) {
            $competition->forceFill(['suspended_at' => now(), 'suspended_reason' => $reason])->save();
        });

        $this->notifyCompetition($competition, 'competition_suspended', 'Tournoi suspendu',
            "{$competition->name} est suspendu par l'équipe Top Maracana. Motif : $reason");
    }

    public function resumeCompetition(User $admin, Competition $competition): void
    {
        $this->audit->record($admin, 'competition_resumed', $competition, ['previous_reason' => $competition->suspended_reason], function () use ($competition) {
            $competition->forceFill(['suspended_at' => null, 'suspended_reason' => null])->save();
        });

        $this->notifyCompetition($competition, 'competition_resumed', 'Tournoi repris', "{$competition->name} reprend : le tournoi n'est plus suspendu.");
    }

    /**
     * Message de l'équipe Top Maracana à l'organisateur et aux capitaines des équipes inscrites.
     * Notification gratuite ; SMS en plus si demandé (payant).
     *
     * @return int nombre de destinataires
     */
    public function messageParticipants(User $admin, Competition $competition, string $title, string $body, bool $sms): int
    {
        $recipients = $this->participants($competition);

        $this->audit->record($admin, 'competition_messaged', $competition,
            ['title' => $title, 'recipients' => $recipients->count(), 'sms' => $sms], fn () => null);

        foreach ($recipients as $user) {
            $this->notify($user, 'admin_message', $title, $body, ['competition_id' => $competition->id]);

            if ($sms && $user->phone) {
                $text = "Maracana - $title : $body";
                config('sms.driver') === 'aqilas'
                    ? SendAqilasSms::dispatch($user->phone, $text, 'broadcast', $competition)
                    : SendSms::dispatch($user->phone, $text);
            }
        }

        return $recipients->count();
    }

    // ── Matchs ────────────────────────────────────────────────

    /** Report : avec une nouvelle date, le match est reprogrammé ; sans, il passe en « date à fixer » */
    public function postpone(User $admin, GameMatch $match, string $reason, ?string $date = null, ?string $time = null): void
    {
        $this->ensureStatus($match, ['scheduled', 'postponed'], 'Seul un match pas encore commencé peut être reporté.');
        $newKickoff = $date ? $this->checkedKickoff($date, $time ?? substr((string) $match->match_time, 0, 5)) : null;

        $this->audit->record($admin, 'match_postponed', $match, ['reason' => $reason] + ($newKickoff ? ['to' => $newKickoff->format('Y-m-d H:i')] : []),
            function () use ($match, $reason, $newKickoff) {
                $match->update(['status_reason' => $reason] + ($newKickoff ? $this->scheduleFields($match, $newKickoff) : ['status' => 'postponed']));
            });

        $this->notifyMatch($match->fresh(), 'match_postponed', 'Match reporté', $this->teamsLabel($match) . ' est reporté'
            . ($newKickoff ? ' au ' . FrenchDate::day($newKickoff) . ' à ' . FrenchDate::time($newKickoff->format('H:i')) : ', nouvelle date à venir')
            . ". Motif : $reason");
    }

    /** Nouvelle date pour un match reporté (admin, ou organisateur depuis l'app) */
    public function reschedule(User $actor, GameMatch $match, string $date, string $time): void
    {
        $this->ensureStatus($match, ['postponed'], 'Seul un match reporté peut être reprogrammé.');
        $kickoff = $this->checkedKickoff($date, $time);

        $this->audit->record($actor, 'match_rescheduled', $match, ['to' => $kickoff->format('Y-m-d H:i')], function () use ($match, $kickoff) {
            $match->update($this->scheduleFields($match, $kickoff));
        });

        $this->notifyMatch($match->fresh(), 'match_rescheduled', 'Nouvelle date',
            $this->teamsLabel($match) . ' : ' . FrenchDate::day($kickoff) . ' à ' . FrenchDate::time($kickoff->format('H:i')) . '.');
    }

    /**
     * Forfait : l'équipe désignée gagne 3-0 (aussi pour un match arrêté en cours de jeu).
     * Le classement et la phase finale avancent comme pour un match joué.
     */
    public function forfeit(User $admin, GameMatch $match, string $winnerTeamId, string $reason): ?string
    {
        $this->ensureStatus($match, ['scheduled', 'postponed', 'ongoing'], 'Ce match est déjà terminé ou annulé.');
        if (!in_array($winnerTeamId, [$match->home_team_id, $match->away_team_id], true)) {
            throw ValidationException::withMessages(['winner' => 'L\'équipe gagnante doit être l\'une des deux équipes du match.']);
        }

        $nextStep = null;
        $homeWins = $winnerTeamId === $match->home_team_id;

        $this->audit->record($admin, 'match_forfeit', $match, ['reason' => $reason, 'winner' => $winnerTeamId, 'was' => $match->status],
            function () use ($match, $winnerTeamId, $reason, $homeWins, &$nextStep) {
                $match->update(['status' => 'played', 'forfeit_winner_id' => $winnerTeamId, 'status_reason' => $reason, 'started_at' => $match->started_at ?? now()]);
                MatchResult::updateOrCreate(['match_id' => $match->id], [
                    'home_score' => $homeWins ? MatchPresenter::FORFEIT_SCORE : 0,
                    'away_score' => $homeWins ? 0 : MatchPresenter::FORFEIT_SCORE,
                    'home_penalty_score' => null,
                    'away_penalty_score' => null,
                ]);

                if ($match->group_id) {
                    $this->standings->recompute($match->group_id);
                }
                $nextStep = $this->knockout->advance($match->fresh(['result']));
            });

        $winner = $homeWins ? $match->homeTeam : $match->awayTeam;
        $this->notifyMatch($match->fresh(), 'match_forfeit', 'Victoire par forfait',
            "{$winner->name} remporte {$this->teamsLabel($match)} par forfait (3-0). Motif : $reason");

        return $nextStep;
    }

    /** Annulation sans résultat : phase de groupes seulement (en phase finale, il faut désigner un vainqueur) */
    public function cancel(User $admin, GameMatch $match, string $reason): ?string
    {
        if ($match->round_type !== 'group') {
            throw ValidationException::withMessages(['reason' => 'Un match de phase finale ne s\'annule pas : déclarez un forfait pour désigner l\'équipe qualifiée.']);
        }
        $this->ensureStatus($match, ['scheduled', 'postponed'], 'Seul un match pas encore commencé peut être annulé.');

        $nextStep = null;
        $this->audit->record($admin, 'match_cancelled', $match, ['reason' => $reason], function () use ($match, $reason, &$nextStep) {
            $match->update(['status' => 'cancelled', 'status_reason' => $reason]);
            $nextStep = $this->knockout->advance($match->fresh());
        });

        $this->notifyMatch($match->fresh(), 'match_cancelled', 'Match annulé', $this->teamsLabel($match) . " est annulé et ne compte pas au classement. Motif : $reason");

        return $nextStep;
    }

    // ── Outils ────────────────────────────────────────────────

    private function ensureStatus(GameMatch $match, array $allowed, string $message): void
    {
        $match->loadMissing('competition');
        if (!in_array($match->status, $allowed, true) || $match->isForfeit()) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    private function checkedKickoff(string $date, string $time): CarbonImmutable
    {
        if (!preg_match('/^\d{2}:\d{2}$/', $time)) {
            throw ValidationException::withMessages(['match_time' => 'Heure invalide (format HH:MM).']);
        }
        $kickoff = CarbonImmutable::parse("$date $time", config('matches.timezone'));
        if ($kickoff->lt(today(config('matches.timezone')))) {
            throw ValidationException::withMessages(['match_date' => 'La nouvelle date ne peut pas être passée.']);
        }

        return $kickoff;
    }

    private function scheduleFields(GameMatch $match, CarbonImmutable $kickoff): array
    {
        $start = CarbonImmutable::parse($match->competition->start_date);

        return ['status' => 'scheduled', 'match_date' => $kickoff->toDateString(), 'match_time' => $kickoff->format('H:i')]
            + SchedulePlanner::calendarFields($start, $kickoff->toDateString());
    }

    private function teamsLabel(GameMatch $match): string
    {
        $match->loadMissing(['homeTeam', 'awayTeam']);

        return "Le match {$match->homeTeam->name} – {$match->awayTeam->name}";
    }

    /** Organisateur + capitaines des équipes inscrites (approuvées), sans doublon */
    private function participants(Competition $competition): Collection
    {
        $captains = Registration::with('team.manager')->where('competition_id', $competition->id)->where('status', 'approved')
            ->get()->pluck('team.manager')->filter();

        return collect([$competition->organizer])->merge($captains)->filter()->unique('id')->values();
    }

    private function notifyCompetition(Competition $competition, string $type, string $title, string $body): void
    {
        foreach ($this->participants($competition) as $user) {
            $this->notify($user, $type, $title, $body, ['competition_id' => $competition->id]);
        }
    }

    /** Capitaines des deux équipes et organisateur */
    private function notifyMatch(GameMatch $match, string $type, string $title, string $body): void
    {
        $match->loadMissing(['homeTeam.manager', 'awayTeam.manager', 'competition.organizer']);
        $users = collect([$match->homeTeam?->manager, $match->awayTeam?->manager, $match->competition?->organizer])->filter()->unique('id');

        foreach ($users as $user) {
            $this->notify($user, $type, $title, $body, ['competition_id' => $match->competition_id, 'match_id' => $match->id]);
        }
    }

    private function notify(User $user, string $type, string $title, string $body, array $data): void
    {
        try {
            $notification = $this->notifications->create($user->id, $type, $title, $body, $data, 'user.' . $user->id);
            $this->fcm->send($user->fcm_token ?? '', $title, $body, ['type' => $type, 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification de décision admin non envoyée', ['user_id' => $user->id, 'type' => $type, 'error' => $e->getMessage()]);
        }
    }
}
