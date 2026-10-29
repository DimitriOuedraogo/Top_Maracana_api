<?php

namespace App\Listeners;

use App\Events\CompetitionFull;
use App\Events\CompetitionLaunched;
use App\Jobs\NotifyCompetitionLaunched;
use App\Models\Group;
use App\Services\GroupService;
use App\Services\MatchService;
use Illuminate\Support\Facades\DB;

class GenerateGroupsAndMatches
{
    public function __construct(
        protected GroupService $groupService,
        protected MatchService $matchService
    ) {
    }

    public function handle(CompetitionFull $event): void
    {
        $competition = $event->competition;

        // Protection : ne jamais générer deux fois pour la même compétition
        if (Group::where('competition_id', $competition->id)->exists()) {
            return;
        }

        // Tout ou rien : si la planification échoue, aucun groupe ni match n'est conservé
        DB::transaction(function () use ($competition) {
            // 1. Générer les groupes
            $groups = $this->groupService->generate($competition);

            // 2. Générer les matchs
            $this->matchService->generate($competition, $groups);

            // 3. Passer le status à ongoing
            $competition->update(['status' => 'ongoing']);
        });

        broadcast(new CompetitionLaunched($competition->fresh()))->toOthers();

        // Notifications « tournoi lancé » : seulement une fois l'approbation validée (commit)
        NotifyCompetitionLaunched::dispatch($competition->id)->afterCommit();
    }
}
