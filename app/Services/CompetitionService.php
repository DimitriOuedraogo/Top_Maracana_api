<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Competition;
use App\Repositories\CompetitionRepository;
use App\Services\Admin\ReviewerMailer;
use App\Services\Scheduling\CompetitionFormat;
use App\Services\Scheduling\CompetitionScheduler;
use App\Support\PrizeDescription;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CompetitionService
{
    /** Buteurs renvoyés par défaut, et au maximum, par GET /competitions/{id}/scorers */
    private const DEFAULT_SCORERS = 3;
    private const MAX_SCORERS = 50;

    /** Réglages de phase finale verrouillés dès le lancement du tournoi */
    private const LOCKED_AFTER_LAUNCH = ['knockout_matches_per_day', 'has_third_place'];

    public function __construct(
        protected CompetitionRepository $competitionRepository,
        protected CompetitionScheduler $scheduler,
        protected CompetitionFinisher $finisher,
        protected ReviewerMailer $reviewerMailer
    ) {
    }

    public function getPublicCompetitions(): array
    {
        $competitions = $this->competitionRepository->getPublic();
        return ['competitions' => $competitions];
    }

    public function getMyCompetitions(): array
    {
        $competitions = $this->competitionRepository->getByOrganizer(Auth::id());

        return [
            'competitions' => $competitions->map(fn (Competition $competition) => $competition->organizerView())->all(),
            'meta' => [
                'review_required'       => Competition::reviewRequired(),
                'drafts_count'          => $competitions->whereIn('status', [Competition::DRAFT, Competition::PENDING_REVIEW])->count(),
                'drafts_limit'          => (int) config('competitions.max_open_drafts'),
                'max_resubmits'         => (int) config('competitions.max_resubmits'),
                'min_days_before_start' => (int) config('competitions.min_days_before_start'),
                'review_hours'          => (int) config('competitions.review_hours'),
            ],
        ];
    }

    public function getById(string $id): array
    {
        $competition = Str::isUuid($id) ? $this->competitionRepository->findById($id) : null;
        $isOrganizer = $competition && $competition->organizer_id === auth('api')->id();

        // Masquée par un admin, ou pas encore publiée : seul son organisateur la voit
        if (!$competition || (!$isOrganizer && ($competition->hidden_at || !$competition->isPublished()))) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        // Récompenses : null tant que le tournoi n'est pas terminé
        return ['competition' => ($isOrganizer ? $competition->organizerView() : $competition->toArray()) + [
            'awards' => $competition->status === 'finished' ? $this->finisher->awards($competition) : null,
        ]];
    }

    /**
     * Création du brouillon : étape 1 seule (nouvelle app) ou corps complet (ancienne app).
     * Même Idempotency-Key : le brouillon déjà créé est renvoyé (requête rejouée sur un mauvais réseau).
     *
     * @return array{competition: array, created: bool}
     */
    public function create(array $data, ?string $creationKey = null): array
    {
        $organizerId = Auth::id();

        if ($creationKey !== null && ($existing = $this->findByCreationKey($organizerId, $creationKey))) {
            return ['competition' => $existing->organizerView(), 'created' => false];
        }

        $this->ensureDraftsLimit($organizerId);

        $data['organizer_id'] = $organizerId;
        $data['status'] = Competition::DRAFT;
        $data['creation_key'] = $creationKey;
        $data['draft_touched_at'] = now();
        $data = $this->resolvePrizes($data);
        unset($data['end_date']); // calculée ci-dessous
        $data = $this->normalizeKnockoutSettings($data, (int) $data['max_teams']);

        // Gestion de l'image poster
        if (isset($data['poster_image'])) {
            $data['poster_image'] = $this->uploadPoster($data['poster_image']);
        }

        // Tout ou rien : un calendrier impossible à planifier annule la création (422)
        try {
            $competition = $this->createDraft($data);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Deux envois simultanés avec la même clé : le premier a gagné
            if ($creationKey !== null && ($existing = $this->findByCreationKey($organizerId, $creationKey))) {
                return ['competition' => $existing->organizerView(), 'created' => false];
            }
            throw $e;
        }

        return ['competition' => $competition->load(['days', 'timeSlots'])->organizerView(), 'created' => true];
    }

    private function findByCreationKey(string $organizerId, string $key): ?Competition
    {
        return Competition::with(['days', 'timeSlots'])->where('organizer_id', $organizerId)->where('creation_key', $key)->first();
    }

    /** Brouillons + Maracanas en attente : 5 au maximum (seulement avec la validation) */
    private function ensureDraftsLimit(string $organizerId): void
    {
        if (!Competition::reviewRequired()) {
            return;
        }

        $limit = (int) config('competitions.max_open_drafts');
        $open = Competition::where('organizer_id', $organizerId)->whereIn('status', [Competition::DRAFT, Competition::PENDING_REVIEW])->count();

        if ($open >= $limit) {
            throw new ApiException("Tu as déjà $limit Maracanas en brouillon ou en attente de validation. Termines-en ou supprimes-en un avant d'en créer un autre.", 409, 'drafts_limit_reached', ['limit' => $limit]);
        }
    }

    private function createDraft(array $data): Competition
    {
        return DB::transaction(function () use ($data) {
            $competition = $this->competitionRepository->create($data);

            // Sauvegarder les jours disponibles
            if (!empty($data['days'])) {
                foreach ($data['days'] as $day) {
                    $competition->days()->create(['day_of_week' => $day]);
                }
            }

            // Sauvegarder les créneaux horaires
            if (!empty($data['time_slots'])) {
                foreach ($data['time_slots'] as $slot) {
                    $competition->timeSlots()->create($slot);
                }
            }

            $this->scheduler->refreshEndDate($competition);

            return $competition;
        });
    }

    /**
     * Enregistre une étape complète d'un brouillon (remplacement complet de ses champs).
     * L'étape précédente doit exister ; la date de l'étape 1 n'est revérifiée qu'à l'envoi.
     */
    public function saveStep(string $id, int $step, array $data): array
    {
        $competition = $this->ownedCompetition($id);
        $this->ensureEditable($competition, draftOnly: true);

        $missing = array_values(array_filter($competition->missingSteps(), fn (int $s) => $s < $step));
        if ($missing !== []) {
            throw new ApiException('Termine d\'abord l\'étape ' . $missing[0] . '.', 422, 'incomplete', ['missing_steps' => $missing]);
        }

        if ($step === 1) {
            $data['registration_fee'] ??= 0;
            $data = $this->normalizeKnockoutSettings($data, (int) $data['max_teams']);
        } elseif ($step === 2) {
            $data['has_third_place'] = (bool) ($data['has_third_place'] ?? false);
            $data = $this->normalizeKnockoutSettings($data, (int) $competition->max_teams);
        } else {
            $data = $this->resolvePrizes($data);
        }

        $data['draft_touched_at'] = now();
        $data['draft_warning_sent_at'] = null;

        $competition = DB::transaction(function () use ($competition, $data) {
            foreach (['days' => fn ($day) => ['day_of_week' => $day], 'time_slots' => fn ($slot) => $slot] as $field => $row) {
                if (array_key_exists($field, $data)) {
                    $relation = $field === 'days' ? $competition->days() : $competition->timeSlots();
                    $relation->delete();
                    foreach ($data[$field] as $item) {
                        $relation->create($row($item));
                    }
                }
            }

            $competition = $this->competitionRepository->update($competition, Arr::except($data, ['days', 'time_slots']));
            $this->scheduler->refreshEndDate($competition);

            return $competition;
        });

        return ['competition' => $competition->organizerView()];
    }

    /** Envoi pour validation (ou publication directe quand la validation n'est pas exigée) */
    public function submit(string $id): array
    {
        return DB::transaction(function () use ($id) {
            $competition = $this->ownedCompetition($id, lock: true);

            if ($competition->status === Competition::PENDING_REVIEW) {
                throw new ApiException('Ce Maracana est déjà en attente de validation.', 409, 'already_submitted');
            }
            if ($competition->status === Competition::FAILED) {
                throw new ApiException('Ce Maracana a été refusé trop de fois : crées-en un nouveau.', 422, 'competition_failed');
            }
            $this->ensureEditable($competition, draftOnly: true);

            if ($missing = $competition->missingSteps()) {
                throw new ApiException('Termine l\'étape ' . $missing[0] . ' avant d\'envoyer ton Maracana.', 422, 'incomplete', ['missing_steps' => $missing]);
            }

            $today = now()->startOfDay();
            if ($competition->start_date->lt($today)) {
                throw new ApiException('La date de début est passée : choisis-en une autre.', 422, 'start_date_passed', ['step' => 1]);
            }

            if (!Competition::reviewRequired()) {
                $competition = $this->competitionRepository->update($competition, ['status' => 'registration_open', 'draft_warning_sent_at' => null]);
                $this->scheduler->refreshEndDate($competition);

                return ['message' => 'Maracana publié : les inscriptions sont ouvertes.', 'competition' => $competition->organizerView()];
            }

            $minDays = (int) config('competitions.min_days_before_start');
            if ($competition->start_date->lt($today->copy()->addDays($minDays))) {
                throw new ApiException("Le Maracana doit commencer au moins $minDays jours après l'envoi, pour laisser le temps de le valider et de recevoir des inscriptions.", 422, 'start_date_too_soon', ['step' => 1, 'min_days' => $minDays]);
            }

            $competition = $this->competitionRepository->update($competition, [
                'status'                => Competition::PENDING_REVIEW,
                'submitted_at'          => now(),
                'submissions_count'     => $competition->submissions_count + 1,
                'draft_warning_sent_at' => null,
            ]);

            $this->reviewerMailer->competitionSubmitted($competition); // après la transaction
            app(UserMailer::class)->submissionReceived($competition); // « demande bien reçue » à l'organisateur

            $hours = (int) config('competitions.review_hours');
            $dueAt = $competition->reviewDueAt();

            return [
                'message' => "Maracana envoyé pour validation. L'équipe Top Maracana te répond sous $hours h, avant le {$dueAt->format('d/m')} à {$dueAt->format('H:i')}.",
                'competition' => $competition->organizerView(),
            ];
        });
    }

    /** Retrait de la demande : de nouveau un brouillon modifiable, sans consommer de renvoi */
    public function withdraw(string $id): array
    {
        return DB::transaction(function () use ($id) {
            $competition = $this->ownedCompetition($id, lock: true);

            if ($competition->status !== Competition::PENDING_REVIEW) {
                throw new ApiException('Ce Maracana n\'est pas en attente de validation.', 409, 'competition_not_pending');
            }

            $competition = $this->competitionRepository->update($competition, [
                'status'                => Competition::DRAFT,
                'draft_touched_at'      => now(),
                'draft_warning_sent_at' => null,
            ]);

            return ['message' => 'Demande retirée : ton Maracana est de nouveau un brouillon.', 'competition' => $competition->organizerView()];
        });
    }

    public function deletePoster(string $id): array
    {
        $competition = $this->ownedCompetition($id);
        $this->ensureEditable($competition);

        if ($competition->poster_image) {
            Storage::disk('public')->delete($competition->poster_image);
        }

        $competition = $this->competitionRepository->update($competition, ['poster_image' => null]);

        return ['competition' => $competition->organizerView()];
    }

    private function ownedCompetition(string $id, bool $lock = false): Competition
    {
        $competition = Str::isUuid($id)
            ? ($lock ? Competition::lockForUpdate()->find($id) : $this->competitionRepository->findById($id))
            : null;

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }

        $competition->ensureNotSuspended();

        return $competition;
    }

    /**
     * En attente ou échoué : jamais modifiable. Avec la validation, seulement un brouillon
     * (un Maracana approuvé ne change plus, sauf son déroulement : inscriptions, résultats, palmarès).
     */
    private function ensureEditable(Competition $competition, bool $draftOnly = false): void
    {
        $blocked = in_array($competition->status, [Competition::PENDING_REVIEW, Competition::FAILED], true)
            || (($draftOnly || Competition::reviewRequired()) && $competition->status !== Competition::DRAFT);

        if ($blocked) {
            $message = match ($competition->status) {
                Competition::PENDING_REVIEW => 'Ce Maracana est en attente de validation : retire la demande pour le modifier.',
                Competition::FAILED         => 'Ce Maracana a été refusé trop de fois : il ne peut plus être modifié.',
                default                     => 'Ce Maracana est publié : il ne peut plus être modifié.',
            };

            throw new ApiException($message, 409, 'competition_not_editable');
        }
    }

    public function update(string $id, array $data): array
    {
        $competition = $this->competitionRepository->findById($id);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }
        $competition->ensureNotSuspended();
        $this->ensureEditable($competition);
        $data['draft_touched_at'] = now();

        // On empêche l'organisateur de changer le status manuellement
        unset($data['status']);

        $data = $this->normalizeKnockoutSettings($data, (int) ($data['max_teams'] ?? $competition->max_teams));
        $this->ensureKnockoutSettingsUnlocked($competition, $data);

        $data = $this->resolvePrizes($data);
        unset($data['end_date']); // calculée ci-dessous

        if (isset($data['poster_image'])) {
            if ($competition->poster_image) {
                Storage::disk('public')->delete($competition->poster_image);
            }
            $data['poster_image'] = $this->uploadPoster($data['poster_image']);
        }

        // Tout ou rien : un calendrier impossible à planifier annule la modification (422)
        $competition = DB::transaction(function () use ($competition, $data) {
            if (isset($data['days'])) {
                $competition->days()->delete();
                foreach ($data['days'] as $day) {
                    $competition->days()->create(['day_of_week' => $day]);
                }
            }

            if (isset($data['time_slots'])) {
                $competition->timeSlots()->delete();
                foreach ($data['time_slots'] as $slot) {
                    $competition->timeSlots()->create($slot);
                }
            }

            $competition = $this->competitionRepository->update($competition, $data);
            $this->scheduler->refreshEndDate($competition);

            return $competition;
        });

        return ['competition' => $competition];
    }

    // Sans phase finale (4 équipes), les réglages reçus sont ignorés
    private function normalizeKnockoutSettings(array $data, int $maxTeams): array
    {
        if (!CompetitionFormat::hasKnockout($maxTeams)) {
            return ['knockout_matches_per_day' => null, 'has_third_place' => false] + $data;
        }

        if (isset($data['knockout_matches_per_day'])) {
            $data['knockout_matches_per_day'] = (int) $data['knockout_matches_per_day'];
        }

        if (array_key_exists('has_third_place', $data)) {
            $data['has_third_place'] = (bool) $data['has_third_place'];
        }

        return $data;
    }

    // La date de fin annoncée ne doit plus bouger une fois le tournoi lancé
    private function ensureKnockoutSettingsUnlocked(Competition $competition, array $data): void
    {
        if (!in_array($competition->status, ['ongoing', 'finished'], true)) {
            return;
        }

        foreach (self::LOCKED_AFTER_LAUNCH as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== $competition->$field) {
                throw new ApiException('Le tournoi est lancé : les réglages de la phase finale ne peuvent plus être modifiés.', 422, 'settings_locked');
            }
        }
    }

    public function delete(string $id): array
    {
        $competition = $this->competitionRepository->findById($id);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }

        if ($competition->poster_image) {
            Storage::disk('public')->delete($competition->poster_image);
        }

        $this->competitionRepository->delete($competition);
        return ['message' => 'Compétition supprimée avec succès.'];
    }

    public function publish(string $id): array
    {
        $competition = $this->competitionRepository->findById($id);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }
        $competition->ensureNotSuspended();

        // Ancienne app : elle ne connaît pas l'envoi pour validation (la nouvelle appelle /submit)
        if (Competition::reviewRequired()) {
            throw new ApiException('Mets à jour l\'application pour envoyer ton Maracana en validation.', 422, 'app_update_required');
        }

        if ($competition->status !== 'draft') {
            throw new \Exception('Seules les compétitions en brouillon peuvent être publiées.', 400);
        }

        // Sans jours ni créneaux, le programme ne pourra pas être généré une fois la compétition pleine
        if (!$competition->days()->exists() || !$competition->timeSlots()->exists()) {
            throw new \Exception('Ajoute au moins un jour et un créneau horaire avant de publier la compétition.', 422);
        }

        $competition = $this->competitionRepository->update($competition, ['status' => 'registration_open']);
        $this->scheduler->refreshEndDate($competition);

        return ['competition' => $competition];
    }

    public function updatePoster(string $id, $file): array
    {
        $competition = $this->competitionRepository->findById($id);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Action non autorisée.', 403);
        }
        $this->ensureEditable($competition);

        if ($competition->poster_image) {
            Storage::disk('public')->delete($competition->poster_image);
        }

        $competition = $this->competitionRepository->update($competition, [
            'poster_image' => $this->uploadPoster($file),
        ]);

        return ['competition' => $competition->organizerView()];
    }

    /**
     * `prizes` (nouvelle app) est prioritaire. Sinon, `prize_description` (ancienne app)
     * est converti en prizes / prize_notes. La colonne prize_description est ensuite
     * régénérée par le modèle.
     */
    private function resolvePrizes(array $data): array
    {
        if (array_key_exists('prizes', $data)) {
            $data['prizes'] = PrizeDescription::normalize($data['prizes']);
        } elseif (array_key_exists('prize_description', $data)) {
            $data = array_merge($data, PrizeDescription::parse($data['prize_description']));
        }

        unset($data['prize_description']);

        return $data;
    }

    private function uploadPoster($file): string
    {
        return $file->store('competitions/posters', 'public');
    }

    public function getApprovedTeams(string $id): array
    {
        $competition = \App\Models\Competition::find($id);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        $teams = \App\Models\Registration::where('competition_id', $id)
            ->where('status', 'approved')
            ->with(['team.players'])
            ->get()
            ->pluck('team');

        return [
            'competition' => $competition->name,
            'status'      => $competition->status,
            'approved_count' => $teams->count(),
            'max_teams'   => $competition->max_teams,
            'teams'       => $teams,
        ];
    }

    public function getKnockoutMatches(string $id): array
    {
        $competition = \App\Models\Competition::find($id);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        $matches = \App\Models\GameMatch::with(['homeTeam', 'awayTeam', 'result'])
            ->where('competition_id', $id)
            ->where('round_type', '!=', 'group')
            ->orderBy('week_number')
            ->orderBy('match_time')
            ->get()
            ->groupBy('round_type');

        return [
            'competition' => $competition->name,
            'knockout' => $matches,
        ];
    }

    /**
     * Classement des buteurs : buts décroissants puis nom (sans contre son camp ni buts non attribués).
     *
     * @param mixed $limit paramètre ?limit= : 3 si absent ou invalide, 50 au maximum
     */
    public function getScorers(string $id, mixed $limit = null): array
    {
        $this->ensureCompetitionExists($id);

        $limit = filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: self::DEFAULT_SCORERS;
        $limit = min($limit, self::MAX_SCORERS);

        $goals = $this->finisher->goalsByPlayer($id);

        $scorers = \App\Models\Player::withTrashed()->with('team')->whereIn('id', array_keys($goals))->get()
            ->sortBy([fn ($a, $b) => $goals[$b->id] <=> $goals[$a->id], ['full_name', 'asc']])
            ->take($limit)
            ->map(fn ($p) => [
                'player' => ['id' => $p->id, 'full_name' => $p->full_name],
                'team'   => ['id' => $p->team->id, 'name' => $p->team->name, 'logo' => $p->team->logo],
                'goals'  => $goals[$p->id],
            ])
            ->values()->all();

        return ['scorers' => $scorers];
    }

    /** Total des cartons de tous les matchs de la compétition */
    public function getStats(string $id): array
    {
        $this->ensureCompetitionExists($id);

        $cards = \App\Models\MatchCard::whereHas('match', fn ($q) => $q->where('competition_id', $id))
            ->select('card_type', DB::raw('COUNT(*) as total'))
            ->groupBy('card_type')
            ->pluck('total', 'card_type');

        return [
            'yellow_cards' => (int) ($cards['yellow'] ?? 0),
            'red_cards'    => (int) ($cards['red'] ?? 0),
        ];
    }

    /** Un identifiant mal formé donne aussi 404 (Postgres refuse de le comparer à un uuid) */
    private function ensureCompetitionExists(string $id): void
    {
        if (!Str::isUuid($id) || !Competition::whereKey($id)->exists()) {
            throw new \Exception('Compétition introuvable.', 404);
        }
    }

    public function getStatistics(string $id): array
    {
        $competition = \App\Models\Competition::with([
            'groups.teams.players',
            'matches.goals.player.team',
            'matches.cards.player.team',
        ])->find($id);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        // ── 1. Meilleur buteur (sans les contre son camp ni les buts non attribués) ──
        $topScorer = \App\Models\MatchGoal::whereHas('match', function ($q) use ($id) {
            $q->where('competition_id', $id);
        })
            ->where('own_goal', false)
            ->whereNotNull('player_id')
            ->select('player_id', DB::raw('COUNT(*) as goals'))
            ->groupBy('player_id')
            ->orderByDesc('goals')
            ->first();

        $topScorerData = null;
        if ($topScorer) {
            $player = \App\Models\Player::with('team')->find($topScorer->player_id);
            $topScorerData = [
                'player' => $player->full_name,
                'team' => $player->team->name,
                'goals' => $topScorer->goals,
            ];
        }

        // Les équipes ne sont plus liées directement à une compétition : on passe par les inscriptions
        $teamIds = \App\Models\Registration::where('competition_id', $id)
            ->where('status', 'approved')
            ->pluck('team_id');

        // ── 2. Meilleur joueur (buts × 3 - jaunes × 1 - rouges × 3) ──
        $players = \App\Models\Player::with('team')->whereIn('team_id', $teamIds)->get();

        $bestPlayerData = null;
        $bestScore = null;

        foreach ($players as $player) {
            $goals = \App\Models\MatchGoal::whereHas('match', function ($q) use ($id) {
                $q->where('competition_id', $id);
            })
                ->where('player_id', $player->id)
                ->where('own_goal', false)
                ->count();

            $yellowCards = \App\Models\MatchCard::whereHas('match', function ($q) use ($id) {
                $q->where('competition_id', $id);
            })
                ->where('player_id', $player->id)
                ->where('card_type', 'yellow')
                ->count();

            $redCards = \App\Models\MatchCard::whereHas('match', function ($q) use ($id) {
                $q->where('competition_id', $id);
            })
                ->where('player_id', $player->id)
                ->where('card_type', 'red')
                ->count();

            $score = ($goals * 3) - ($yellowCards * 1) - ($redCards * 3);

            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $bestPlayerData = [
                    'player' => $player->full_name,
                    'team' => $player->team->name,
                    'goals' => $goals,
                    'yellow_cards' => $yellowCards,
                    'red_cards' => $redCards,
                    'score' => $score,
                ];
            }
        }

        // ── 3. Meilleur gardien ───────────────────────────────────
// Compter les buts encaissés par équipe sur TOUTE la compétition

        $teams = \App\Models\Team::whereIn('id', $teamIds)->get();

        $bestGoalkeeperData = null;
        $minGoalsAgainst = null;

        foreach ($teams as $team) {
            // Buts encaissés en tant qu'équipe domicile
            $goalsAgainstHome = \App\Models\MatchResult::whereHas('match', function ($q) use ($id, $team) {
                $q->where('competition_id', $id)
                    ->where('home_team_id', $team->id)
                    ->where('status', 'played');
            })->sum('away_score');

            // Buts encaissés en tant qu'équipe extérieure
            $goalsAgainstAway = \App\Models\MatchResult::whereHas('match', function ($q) use ($id, $team) {
                $q->where('competition_id', $id)
                    ->where('away_team_id', $team->id)
                    ->where('status', 'played');
            })->sum('home_score');

            $totalGoalsAgainst = $goalsAgainstHome + $goalsAgainstAway;

            if ($minGoalsAgainst === null || $totalGoalsAgainst < $minGoalsAgainst) {
                $minGoalsAgainst = $totalGoalsAgainst;

                $goalkeeper = \App\Models\Player::where('team_id', $team->id)
                    ->where('is_goalkeeper', true)
                    ->first();

                if ($goalkeeper) {
                    $bestGoalkeeperData = [
                        'player' => $goalkeeper->full_name,
                        'team' => $team->name,
                        'goals_against' => $totalGoalsAgainst,
                    ];
                }
            }
        }
        return [
            'competition' => $competition->name,
            'top_scorer' => $topScorerData,
            'best_player' => $bestPlayerData,
            'best_goalkeeper' => $bestGoalkeeperData,
        ];
    }

}