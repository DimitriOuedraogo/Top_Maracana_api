<?php

namespace App\Console\Commands;

use App\Models\GameMatch;
use App\Models\MatchGoal;
use App\Support\MatchPresenter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Le score d'un match se calcule désormais à partir des buts enregistrés.
 * Cette commande repère les matchs dont le score enregistré (match_results) dépasse les buts
 * enregistrés, et crée les buts manquants comme « non attribués » (sans buteur ni minute),
 * pour que le score reste identique. Sans --apply, elle n'affiche que le diagnostic.
 */
class BackfillMatchGoals extends Command
{
    protected $signature = 'matches:backfill-goals {--apply : Créer les buts manquants (sinon : diagnostic seulement)}';

    protected $description = 'Vérifie que les scores enregistrés correspondent aux buts, et crée les buts non attribués manquants';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $toCreate = 0;
        $anomalies = 0;

        $matches = GameMatch::with(['result', 'goals', 'homeTeam', 'awayTeam', 'competition'])
            ->whereHas('result')
            ->orderBy('match_date')
            ->get();

        foreach ($matches as $match) {
            $recorded = ['home' => (int) $match->result->home_score, 'away' => (int) $match->result->away_score];
            $fromGoals = MatchPresenter::score($match);
            $orphans = $match->goals->whereNull('team_id')->count();

            if ($recorded === $fromGoals && $orphans === 0) {
                continue;
            }

            $missing = ['home' => max(0, $recorded['home'] - $fromGoals['home']), 'away' => max(0, $recorded['away'] - $fromGoals['away'])];
            // Plus de buts que le score enregistré, ou buts sans équipe : à examiner à la main, jamais supprimés
            $anomaly = $fromGoals['home'] > $recorded['home'] || $fromGoals['away'] > $recorded['away'] || $orphans > 0;
            $anomalies += (int) $anomaly;
            if (!$anomaly) {
                $toCreate += $missing['home'] + $missing['away'];
            }

            $rows[] = [
                $match->competition->name,
                "{$match->homeTeam->name} – {$match->awayTeam->name}",
                $match->status,
                "{$recorded['home']}-{$recorded['away']}",
                "{$fromGoals['home']}-{$fromGoals['away']}",
                $anomaly ? 'à examiner' . ($orphans ? " ($orphans but(s) sans équipe)" : '') : "+{$missing['home']} / +{$missing['away']}",
            ];

            if ($apply && !$anomaly) {
                DB::transaction(function () use ($match, $missing) {
                    foreach (['home' => $match->home_team_id, 'away' => $match->away_team_id] as $side => $teamId) {
                        for ($i = 0; $i < $missing[$side]; $i++) {
                            MatchGoal::create(['match_id' => $match->id, 'team_id' => $teamId, 'player_id' => null, 'own_goal' => false, 'minute' => null]);
                        }
                    }
                });
            }
        }

        $this->info("{$matches->count()} match(s) avec un score enregistré.");

        if (empty($rows)) {
            $this->info('Tous les scores correspondent aux buts enregistrés : rien à faire.');
            return self::SUCCESS;
        }

        $this->table(['Maracana', 'Match', 'Statut', 'Score enregistré', 'Score des buts', 'Buts à créer (dom. / ext.)'], $rows);

        if ($apply) {
            $this->info("Buts non attribués créés : $toCreate.");
        } else {
            $this->warn("Diagnostic seulement : $toCreate but(s) non attribué(s) à créer. Relancer avec --apply pour les créer.");
        }

        if ($anomalies > 0) {
            $this->error("$anomalies match(s) à examiner à la main (non modifiés).");
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
