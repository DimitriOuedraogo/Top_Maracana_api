<?php

namespace App\Services;

use App\Models\Team;
use App\Repositories\TeamRepository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TeamService
{
    public function __construct(
        protected TeamRepository $teamRepository
    ) {
    }

    // ── Lister toutes les équipes ─────────────────────────────
    public function getAll(): array
    {
        $teams = $this->teamRepository->getAll();
        return ['teams' => $teams];
    }

    // ── Mes équipes (manager connecté) ────────────────────────
    public function getMyTeams(): array
    {
        $teams = $this->teamRepository->findByManager(Auth::id());

        $formatted = $teams->map(function ($team) {
            return [
                'id'             => $team->id,
                'name'           => $team->name,
                'logo'           => $team->logo,
                'players_count'  => $team->players->count(),
                'players'        => $team->players,
                'registrations'  => $team->registrations->map(fn ($reg) => [
                    'id'           => $reg->id,
                    'status'       => $reg->status,
                    'rejection'    => $reg->rejection,
                    'created_at'   => $reg->created_at,
                    'competition'  => [
                        'id'     => $reg->competition->id,
                        'name'   => $reg->competition->name,
                        'status' => $reg->competition->status,
                        'players_per_team' => $reg->competition->players_per_team,
                    ],
                    'players_count' => $reg->players->count(),
                    'players'       => $reg->players,
                ]),
            ];
        });

        return ['teams' => $formatted];
    }

    // ── Détail d'une équipe ───────────────────────────────────
    public function getById(string $id): array
    {
        $team = $this->teamRepository->findById($id);

        if (!$team) {
            throw new \Exception('Équipe introuvable.', 404);
        }

        return ['team' => $team];
    }

    // ── Créer une équipe (indépendante de toute compétition) ──
    public function create(array $data): array
    {
        $players = $data['players'] ?? [];
        $this->checkGoalkeepers($players);

        $data['manager_id'] = Auth::id();

        if (isset($data['logo'])) {
            $data['logo'] = $this->uploadLogo($data['logo']);
        }

        $team = $this->teamRepository->create($data);

        foreach ($players as $player) {
            $team->players()->create($player);
        }

        return ['team' => $team->load('players')];
    }

    // ── Statistiques des joueurs, tous tournois confondus (capitaine) ──
    public function getStats(string $id): array
    {
        $team = Str::isUuid($id) ? Team::find($id) : null;

        if (!$team) {
            throw new \Exception('Équipe introuvable.', 404);
        }

        if ($team->manager_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }

        $players = $team->players()
            ->withCount([
                'goals'                 => fn ($q) => $q->where('own_goal', false),
                'cards as yellow_cards' => fn ($q) => $q->where('card_type', 'yellow'),
                'cards as red_cards'    => fn ($q) => $q->where('card_type', 'red'),
            ])
            ->orderByDesc('goals_count')
            ->orderBy('full_name')
            ->get();

        return ['players' => $players->map(fn ($player) => [
            'id'           => $player->id,
            'full_name'    => $player->full_name,
            'goals'        => $player->goals_count,
            'yellow_cards' => $player->yellow_cards,
            'red_cards'    => $player->red_cards,
        ])->all()];
    }

    // ── Modifier une équipe ───────────────────────────────────
    public function update(string $id, array $data): array
    {
        $team = $this->teamRepository->findById($id);

        if (!$team) {
            throw new \Exception('Équipe introuvable.', 404);
        }

        if ($team->manager_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }

        if (!empty($data['players'])) {
            $this->checkGoalkeepers($data['players']);

            $team->players()->delete();
            foreach ($data['players'] as $player) {
                $team->players()->create($player);
            }
        }

        if (isset($data['logo'])) {
            // Chemin stocké en base (l'attribut logo renvoie l'URL complète)
            if ($oldLogo = $team->getRawOriginal('logo')) {
                Storage::disk('public')->delete($oldLogo);
            }
            $data['logo'] = $this->uploadLogo($data['logo']);
        }

        $team = $this->teamRepository->update($team, $data);
        return ['team' => $team];
    }

    // ── Supprimer une équipe ──────────────────────────────────
    public function delete(string $id): array
    {
        $team = $this->teamRepository->findById($id);

        if (!$team) {
            throw new \Exception('Équipe introuvable.', 404);
        }

        if ($team->manager_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }

        if ($logo = $team->getRawOriginal('logo')) {
            Storage::disk('public')->delete($logo);
        }

        $this->teamRepository->delete($team);
        return ['message' => 'Équipe supprimée avec succès.'];
    }

    // ── Upload logo ───────────────────────────────────────────
    // Effectif d'une équipe : au moins 1 gardien, sans maximum (création et modification)
    private function checkGoalkeepers(array $players): void
    {
        if (collect($players)->where('is_goalkeeper', true)->isEmpty()) {
            throw new \Exception('Vous devez avoir au moins 1 gardien de but.', 400);
        }
    }

    private function uploadLogo($file): string
    {
        return $file->store('teams/logos', 'public');
    }
}