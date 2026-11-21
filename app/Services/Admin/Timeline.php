<?php

namespace App\Services\Admin;

use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCorrection;
use App\Models\Registration;
use App\Models\Team;
use App\Support\MatchPresenter;
use Illuminate\Support\Collection;

/**
 * Historique d'un Maracana ou d'une équipe : tout ce qui lui est arrivé, dans l'ordre (le plus récent d'abord).
 * Construit à partir des tables existantes ; en cas de litige, la réponse est là.
 */
class Timeline
{
    /** @return Collection<int, array{at: \Carbon\CarbonInterface, icon: string, color: string, text: string}> */
    public function competition(Competition $competition): Collection
    {
        $events = collect([$this->event($competition->created_at, 'heroicon-o-trophy', 'primary', 'Maracana créé par ' . ($competition->organizer?->name ?? '?'))]);

        foreach (Registration::with('team')->where('competition_id', $competition->id)->get() as $r) {
            $events->push($this->event($r->created_at, 'heroicon-o-user-group', 'info', "Inscription de {$r->team?->name}"));
            if ($r->status !== 'pending' && $r->updated_at?->gt($r->created_at)) {
                $events->push($this->event($r->updated_at, $r->status === 'approved' ? 'heroicon-o-check-circle' : 'heroicon-o-x-circle',
                    $r->status === 'approved' ? 'success' : 'danger', ($r->status === 'approved' ? 'Inscription acceptée : ' : 'Inscription refusée : ') . $r->team?->name));
            }
        }

        $matches = GameMatch::with(['homeTeam', 'awayTeam', 'goals'])->where('competition_id', $competition->id)->get();
        if ($first = $matches->where('round_type', 'group')->sortBy('created_at')->first()) {
            $events->push($this->event($first->created_at, 'heroicon-o-rocket-launch', 'primary', 'Tournoi lancé : groupes et calendrier générés'));
        }
        foreach ($matches->where('round_type', '!=', 'group')->groupBy('round_type') as $round => $roundMatches) {
            $events->push($this->event($roundMatches->min('created_at'), 'heroicon-o-arrows-right-left', 'primary',
                'Phase finale : ' . mb_strtolower(CompetitionOverview::ROUND_LABELS[$round] ?? $round) . ' programmé(e)s'));
        }
        foreach ($matches->where('status', 'played') as $m) {
            $s = MatchPresenter::score($m);
            $events->push($this->event($m->updated_at, 'heroicon-o-flag', 'gray', "Match terminé : {$m->homeTeam?->name} {$s['home']}-{$s['away']} {$m->awayTeam?->name}"));
        }

        foreach (MatchCorrection::with(['user', 'match.homeTeam', 'match.awayTeam'])->whereIn('match_id', $matches->pluck('id'))->get() as $c) {
            $events->push($this->event($c->created_at, 'heroicon-o-pencil-square', 'warning',
                'Résultat corrigé par ' . ($c->user?->name ?? '?') . " : {$c->match?->homeTeam?->name} vs {$c->match?->awayTeam?->name}"
                . ' (' . $this->score($c->score_before) . ' → ' . $this->score($c->score_after) . ')'));
        }

        foreach (\App\Models\Report::with('reporter')->where('reportable_type', $competition->getMorphClass())->where('reportable_id', $competition->id)->get() as $report) {
            $events->push($this->event($report->created_at, 'heroicon-o-flag', 'danger',
                'Signalement (' . (\App\Models\Report::REASONS[$report->reason] ?? $report->reason) . ') par ' . ($report->reporter?->name ?? '?')));
        }

        $this->adminActions($events, [[$competition->getMorphClass(), [$competition->id]], [(new GameMatch())->getMorphClass(), $matches->pluck('id')->all()]]);

        return $this->sorted($events);
    }

    public function team(Team $team): Collection
    {
        $events = collect([$this->event($team->created_at, 'heroicon-o-user-group', 'primary', 'Équipe créée par ' . ($team->manager?->name ?? '?'))]);

        foreach ($team->registrations()->with('competition')->get() as $r) {
            $events->push($this->event($r->created_at, 'heroicon-o-clipboard-document-check', 'info', "Inscription à {$r->competition?->name}"));
            if ($r->status !== 'pending' && $r->updated_at?->gt($r->created_at)) {
                $events->push($this->event($r->updated_at, $r->status === 'approved' ? 'heroicon-o-check-circle' : 'heroicon-o-x-circle',
                    $r->status === 'approved' ? 'success' : 'danger', ($r->status === 'approved' ? 'Acceptée à ' : 'Refusée à ') . $r->competition?->name));
            }
        }

        foreach (TeamStats::matches($team)->with(['homeTeam', 'awayTeam', 'goals', 'competition'])->where('status', 'played')->get() as $m) {
            $s = MatchPresenter::score($m);
            $events->push($this->event($m->updated_at, 'heroicon-o-flag', 'gray',
                "{$m->homeTeam?->name} {$s['home']}-{$s['away']} {$m->awayTeam?->name} ({$m->competition?->name})"));
        }

        foreach (Competition::where('winner_id', $team->id)->get() as $c) {
            $events->push($this->event($c->updated_at, 'heroicon-o-trophy', 'success', "Vainqueur de {$c->name}"));
        }

        if ($team->manager) {
            $this->adminActions($events, [[$team->manager->getMorphClass(), [$team->manager->id]]]);
        }

        return $this->sorted($events);
    }

    /** @param list<array{0: string, 1: array}> $subjects [type, ids] */
    private function adminActions(Collection $events, array $subjects): void
    {
        $query = AdminAction::with('admin');
        $query->where(function ($q) use ($subjects) {
            foreach ($subjects as [$type, $ids]) {
                $q->orWhere(fn ($w) => $w->where('subject_type', $type)->whereIn('subject_id', array_map('strval', $ids)));
            }
        });

        foreach ($query->get() as $action) {
            $reason = $action->details['reason'] ?? null;
            $events->push($this->event($action->created_at, 'heroicon-o-shield-check', 'danger',
                'Admin · ' . $action->label() . " : {$action->subject_label}" . ($reason ? " — $reason" : '') . ' (' . ($action->admin?->name ?? 'admin') . ')'));
        }
    }

    private function score(?array $score): string
    {
        return $score ? ($score['home'] ?? '?') . '-' . ($score['away'] ?? '?') : '?';
    }

    private function sorted(Collection $events): Collection
    {
        return $events->filter(fn ($e) => $e['at'] !== null)->sortByDesc(fn ($e) => $e['at']->getTimestamp())->values();
    }

    private function event($at, string $icon, string $color, string $text): array
    {
        return ['at' => $at, 'icon' => $icon, 'color' => $color, 'text' => $text];
    }
}
