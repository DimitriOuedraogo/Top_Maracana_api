<?php

namespace App\Http\Controllers;

use App\Http\Requests\Competitions\SaveCompetitionStepRequest;
use App\Http\Requests\Competitions\StoreCompetitionRequest;
use App\Http\Requests\Competitions\UpdateCompetitionRequest;
use App\Http\Requests\Competitions\UploadPosterRequest;
use App\Http\Requests\Competitions\UpdateAwardsRequest;
use App\Services\CompetitionFinisher;
use App\Services\CompetitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @OA\Schema(
 *     schema="Prize",
 *     required={"type"},
 *     description="Récompense d'une compétition. Au moins amount ou item doit être renseigné.",
 *     @OA\Property(property="type", type="string", enum={"rank", "top_scorer", "best_player", "best_goalkeeper"}, example="rank"),
 *     @OA\Property(property="rank", type="integer", nullable=true, minimum=1, maximum=3, description="Obligatoire si type = rank, sinon null", example=1),
 *     @OA\Property(property="amount", type="integer", nullable=true, minimum=0, description="Montant en FCFA", example=500000),
 *     @OA\Property(property="item", type="string", nullable=true, maxLength=100, description="Lot en texte libre", example="Trophée + médailles")
 * )
 *
 * @OA\Tag(name="Compétitions", description="Gestion des compétitions")
 */
class CompetitionController extends Controller
{
    public function __construct(
        protected CompetitionService $competitionService
    ) {
    }

    /**
     * @OA\Get(
     *     path="/competitions",
     *     summary="Lister toutes les compétitions publiques",
     *     tags={"Compétitions"},
     *     @OA\Response(
     *         response=200,
     *         description="Liste des compétitions",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competitions", type="object",
     *                 @OA\Property(property="data", type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                         @OA\Property(property="name", type="string", example="Tournoi Maracana"),
     *                         @OA\Property(property="location", type="string", example="Ouagadougou"),
     *                         @OA\Property(property="status", type="string", enum={"registration_open","full","ongoing","finished"}, example="registration_open"),
     *                         @OA\Property(property="start_date", type="string", format="date", example="2026-03-15"),
     *                         @OA\Property(property="end_date", type="string", format="date", nullable=true, description="Calculée par le backend : estimée avant la génération des matchs, puis date du dernier match. Ignorée si elle est envoyée.", example="2026-12-05"),
     *                         @OA\Property(property="max_teams", type="integer", enum={4, 8, 16, 32}, example=8),
     *                         @OA\Property(property="players_per_team", type="integer", example=11),
     *                         @OA\Property(property="registration_fee", type="number", example=5000),
     *                         @OA\Property(property="prizes", type="array", @OA\Items(ref="#/components/schemas/Prize")),
     *                         @OA\Property(property="prize_notes", type="string", nullable=true, maxLength=500, example="Trophée : offert par la mairie"),
     *                         @OA\Property(property="prize_description", type="string", nullable=true, deprecated=true, description="Ancien format texte (anciennes versions de l'app). En réponse : généré à partir de prizes + prize_notes. En requête : converti en prizes / prize_notes si prizes est absent.", example="1er: 500 000 FCFA + Trophée | 2e: 250 000 FCFA"),
     *                         @OA\Property(property="age_min", type="integer", nullable=true, example=18),
     *                         @OA\Property(property="age_max", type="integer", nullable=true, example=40),
     *                         @OA\Property(property="poster_image", type="string", nullable=true, example="competitions/poster.jpg"),
     *                         @OA\Property(property="winner_id", type="string", format="uuid", nullable=true, example=null),
     *                         @OA\Property(property="top_scorer_id", type="string", format="uuid", nullable=true, example=null),
     *                         @OA\Property(property="best_player_id", type="string", format="uuid", nullable=true, example=null),
     *                         @OA\Property(property="best_goalkeeper_id", type="string", format="uuid", nullable=true, example=null)
     *                     )
     *                 )
     *             )
     *         )
     *     )
     * )
     */
    public function index(): JsonResponse
    {
        try {
            $result = $this->competitionService->getPublicCompetitions();
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/my",
     *     summary="Lister les compétitions de l'organisateur connecté",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Mes compétitions",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competitions", type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                     @OA\Property(property="name", type="string", example="Tournoi Maracana"),
     *                     @OA\Property(property="location", type="string", example="Ouagadougou"),
     *                     @OA\Property(property="status", type="string", enum={"registration_open","full","ongoing","finished"}, example="ongoing"),
     *                     @OA\Property(property="start_date", type="string", format="date", example="2026-03-15"),
     *                     @OA\Property(property="end_date", type="string", format="date", nullable=true, description="Calculée par le backend : estimée avant la génération des matchs, puis date du dernier match. Ignorée si elle est envoyée.", example="2026-12-05"),
     *                     @OA\Property(property="max_teams", type="integer", enum={4, 8, 16, 32}, example=8),
     *                     @OA\Property(property="players_per_team", type="integer", example=11),
     *                     @OA\Property(property="registration_fee", type="number", example=5000),
     *                     @OA\Property(property="prizes", type="array", @OA\Items(ref="#/components/schemas/Prize")),
     *                     @OA\Property(property="prize_notes", type="string", nullable=true, example=null),
     *                     @OA\Property(property="prize_description", type="string", nullable=true, deprecated=true, description="Ancien format texte, généré à partir de prizes + prize_notes", example=null),
     *                     @OA\Property(property="age_min", type="integer", nullable=true, example=null),
     *                     @OA\Property(property="age_max", type="integer", nullable=true, example=null),
     *                     @OA\Property(property="poster_image", type="string", nullable=true, example=null),
     *                     @OA\Property(property="winner_id", type="string", format="uuid", nullable=true, example=null),
     *                     @OA\Property(property="top_scorer_id", type="string", format="uuid", nullable=true, example=null),
     *                     @OA\Property(property="best_player_id", type="string", format="uuid", nullable=true, example=null),
     *                     @OA\Property(property="best_goalkeeper_id", type="string", format="uuid", nullable=true, example=null)
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=401, description="Non authentifié",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Non authentifié.")
     *         )
     *     )
     * )
     */
    public function myCompetitions(): JsonResponse
    {
        try {
            $result = $this->competitionService->getMyCompetitions();
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/{id}",
     *     summary="Afficher le détail d'une compétition",
     *     tags={"Compétitions"},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID de la compétition",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Détail de la compétition",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="object",
     *                 @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                 @OA\Property(property="name", type="string", example="Tournoi Maracana"),
     *                 @OA\Property(property="location", type="string", example="Ouagadougou"),
     *                 @OA\Property(property="status", type="string", enum={"registration_open","full","ongoing","finished"}, example="finished"),
     *                 @OA\Property(property="start_date", type="string", format="date", example="2026-03-15"),
     *                 @OA\Property(property="end_date", type="string", format="date", nullable=true, description="Calculée par le backend : estimée avant la génération des matchs, puis date du dernier match. Ignorée si elle est envoyée.", example="2026-12-05"),
     *                 @OA\Property(property="max_teams", type="integer", enum={4, 8, 16, 32}, example=8),
     *                 @OA\Property(property="players_per_team", type="integer", example=11),
     *                 @OA\Property(property="registration_fee", type="number", example=5000),
     *                 @OA\Property(property="prizes", type="array", @OA\Items(ref="#/components/schemas/Prize")),
     *                 @OA\Property(property="prize_notes", type="string", nullable=true, maxLength=500, example="Trophée : offert par la mairie"),
     *                 @OA\Property(property="prize_description", type="string", nullable=true, deprecated=true, description="Ancien format texte (anciennes versions de l'app). En réponse : généré à partir de prizes + prize_notes. En requête : converti en prizes / prize_notes si prizes est absent.", example="1er: 500 000 FCFA + Trophée | 2e: 250 000 FCFA"),
     *                 @OA\Property(property="age_min", type="integer", nullable=true, example=18),
     *                 @OA\Property(property="age_max", type="integer", nullable=true, example=40),
     *                 @OA\Property(property="poster_image", type="string", nullable=true, example="competitions/poster.jpg"),
     *                 @OA\Property(property="matches_per_day", type="integer", minimum=1, maximum=6, description="Au moins autant de créneaux horaires que de matchs par jour", example=2),
     *                 @OA\Property(property="knockout_matches_per_day", type="integer", nullable=true, minimum=1, description="Matchs par jour en phase finale, de 1 à matches_per_day. Null = matches_per_day. Ignoré pour 4 équipes. Verrouillé dès le lancement (422 settings_locked).", example=1),
     *                 @OA\Property(property="has_third_place", type="boolean", description="Petite finale entre les perdants des demies. False par défaut. Ignoré pour 4 équipes. Verrouillé dès le lancement (422 settings_locked).", example=false),
     *                 @OA\Property(property="awards", type="object", nullable=true, description="Récompenses, null tant que le tournoi n'est pas terminé",
     *                     @OA\Property(property="winner", type="object", nullable=true, @OA\Property(property="id", type="string"), @OA\Property(property="name", type="string"), @OA\Property(property="logo", type="string", nullable=true)),
     *                     @OA\Property(property="third_place", type="object", nullable=true, description="3e du tournoi, null sans petite finale", @OA\Property(property="id", type="string"), @OA\Property(property="name", type="string"), @OA\Property(property="logo", type="string", nullable=true)),
     *                     @OA\Property(property="top_scorer", type="object", nullable=true, @OA\Property(property="id", type="string"), @OA\Property(property="full_name", type="string"), @OA\Property(property="team", type="object"), @OA\Property(property="goals", type="integer", example=5)),
     *                     @OA\Property(property="best_player", type="object", nullable=true, @OA\Property(property="id", type="string"), @OA\Property(property="full_name", type="string"), @OA\Property(property="team", type="object")),
     *                     @OA\Property(property="best_goalkeeper", type="object", nullable=true, @OA\Property(property="id", type="string"), @OA\Property(property="full_name", type="string"), @OA\Property(property="team", type="object"))
     *                 ),
     *                 @OA\Property(property="winner_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440000"),
     *                 @OA\Property(property="top_scorer_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440001"),
     *                 @OA\Property(property="best_player_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440002"),
     *                 @OA\Property(property="best_goalkeeper_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440003"),
     *                 @OA\Property(property="winner", type="object", nullable=true,
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                     @OA\Property(property="name", type="string", example="Les Lions 8")
     *                 ),
     *                 @OA\Property(property="top_scorer", type="object", nullable=true,
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                     @OA\Property(property="full_name", type="string", example="Joueur 1"),
     *                     @OA\Property(property="team", type="object",
     *                         @OA\Property(property="name", type="string", example="Les Lions 8")
     *                     )
     *                 ),
     *                 @OA\Property(property="best_player", type="object", nullable=true,
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440002"),
     *                     @OA\Property(property="full_name", type="string", example="Joueur 2"),
     *                     @OA\Property(property="team", type="object",
     *                         @OA\Property(property="name", type="string", example="Les Lions 5")
     *                     )
     *                 ),
     *                 @OA\Property(property="best_goalkeeper", type="object", nullable=true,
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440003"),
     *                     @OA\Property(property="full_name", type="string", example="Gardien 1"),
     *                     @OA\Property(property="team", type="object",
     *                         @OA\Property(property="name", type="string", example="Les Lions 3")
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Compétition introuvable.")
     *         )
     *     )
     * )
     */
    public function show(string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->getById($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/competitions",
     *     summary="Créer une nouvelle compétition",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"name","location","start_date","max_teams","players_per_team","days","time_slots","matches_per_day"},
     *             @OA\Property(property="name", type="string", example="Tournoi Maracana"),
     *             @OA\Property(property="location", type="string", example="Ouagadougou"),
     *             @OA\Property(property="start_date", type="string", format="date", example="2026-04-01"),
     *             @OA\Property(property="end_date", type="string", format="date", nullable=true, description="Calculée par le backend : estimée avant la génération des matchs, puis date du dernier match. Ignorée si elle est envoyée.", example="2026-12-05"),
     *             @OA\Property(property="max_teams", type="integer", enum={4, 8, 16, 32}, example=8),
     *             @OA\Property(property="players_per_team", type="integer", example=11),
     *             @OA\Property(property="matches_per_day", type="integer", minimum=1, maximum=6, description="Au moins autant de créneaux horaires que de matchs par jour", example=2),
     *             @OA\Property(property="knockout_matches_per_day", type="integer", nullable=true, minimum=1, description="Matchs par jour en phase finale, de 1 à matches_per_day. Null = matches_per_day. Ignoré pour 4 équipes. Verrouillé dès le lancement (422 settings_locked).", example=1),
     *             @OA\Property(property="has_third_place", type="boolean", description="Petite finale entre les perdants des demies. False par défaut. Ignoré pour 4 équipes. Verrouillé dès le lancement (422 settings_locked).", example=false),
     *             @OA\Property(property="days", type="array", @OA\Items(type="integer"), example={6,0}),
     *             @OA\Property(
     *                 property="time_slots",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="start_time", type="string", example="10:00"),
     *                     @OA\Property(property="end_time", type="string", example="12:00")
     *                 )
     *             ),
     *             @OA\Property(property="registration_fee", type="number", nullable=true, example=5000),
     *             @OA\Property(property="prizes", type="array", @OA\Items(ref="#/components/schemas/Prize")),
     *             @OA\Property(property="prize_notes", type="string", nullable=true, maxLength=500, example="Trophée : offert par la mairie"),
     *             @OA\Property(property="prize_description", type="string", nullable=true, deprecated=true, description="Ancien format texte (anciennes versions de l'app). En réponse : généré à partir de prizes + prize_notes. En requête : converti en prizes / prize_notes si prizes est absent.", example="1er: 500 000 FCFA + Trophée | 2e: 250 000 FCFA"),
     *             @OA\Property(property="age_min", type="integer", nullable=true, example=18),
     *             @OA\Property(property="age_max", type="integer", nullable=true, example=40)
     *         )
     *     ),
     *     @OA\Response(
     *         response=201,
     *         description="Compétition créée avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true)
     *         )
     *     ),
     *     @OA\Response(response=401, description="Non authentifié"),
     *     @OA\Response(response=422, description="Erreur de validation")
     * )
     */
    public function store(StoreCompetitionRequest $request): JsonResponse
    {
        try {
            $key = $request->header('Idempotency-Key');
            $key = is_string($key) && trim($key) !== '' ? mb_substr(trim($key), 0, 100) : null;

            ['competition' => $competition, 'created' => $created] = $this->competitionService->create($request->validated(), $key);
            return response()->json(['success' => true, 'competition' => $competition], $created ? 201 : 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Put(
     *     path="/competitions/{id}/steps/{step}",
     *     summary="Enregistrer une étape complète d'un brouillon (formulaire en 3 étapes)",
     *     description="Remplacement complet des champs de l'étape (un champ facultatif absent est remis à vide). Étape 1 : name, location, start_date, max_teams, players_per_team, registration_fee?, age_min?, age_max?. Étape 2 : days[], matches_per_day, time_slots[], knockout_matches_per_day?, has_third_place?. Étape 3 : prizes[] (rangs 1 et 2 obligatoires), prize_notes?. Brouillon seulement ; l'étape précédente doit être faite. La date de début n'est revérifiée qu'à l'envoi.",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="step", in="path", required=true, @OA\Schema(type="integer", enum={1, 2, 3})),
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object")),
     *     @OA\Response(response=200, description="{ success, competition } avec completed_step, draft_expires_at et review"),
     *     @OA\Response(response=409, description="competition_not_editable (en attente, publié ou échoué)"),
     *     @OA\Response(response=422, description="validation_failed (errors par champ), incomplete (missing_steps), competition_suspended")
     * )
     */
    public function saveStep(SaveCompetitionStepRequest $request, string $id, int $step): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->competitionService->saveStep($id, $step, $request->stepData())], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/competitions/{id}/submit",
     *     summary="Envoyer un brouillon pour validation par l'équipe Top Maracana",
     *     description="Validation exigée (COMPETITION_REVIEW_REQUIRED) : draft → pending_review ; la date de début doit être au moins min_days_before_start jours après l'envoi. Sinon : draft → registration_open directement.",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Response(response=200, description="{ success, message, competition }"),
     *     @OA\Response(response=409, description="already_submitted, competition_not_editable"),
     *     @OA\Response(response=422, description="incomplete (missing_steps), start_date_passed (step), start_date_too_soon (step, min_days), competition_failed, competition_suspended")
     * )
     */
    public function submit(string $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->competitionService->submit($id)], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/competitions/{id}/withdraw",
     *     summary="Retirer sa demande de validation (en attente → brouillon, sans consommer de renvoi)",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Response(response=200, description="{ success, message, competition }"),
     *     @OA\Response(response=409, description="competition_not_pending")
     * )
     */
    public function withdraw(string $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->competitionService->withdraw($id)], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Delete(
     *     path="/competitions/{id}/poster",
     *     summary="Retirer l'affiche",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Response(response=200, description="{ success, competition }"),
     *     @OA\Response(response=409, description="competition_not_editable")
     * )
     */
    public function deletePoster(string $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->competitionService->deletePoster($id)], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/competitions/{id}",
     *     summary="Modifier une compétition (multipart/form-data)",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID de la compétition",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\RequestBody(
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="name", type="string", nullable=true, example="Tournoi Maracana 2026"),
     *                 @OA\Property(property="location", type="string", nullable=true, example="Bobo-Dioulasso"),
     *                 @OA\Property(property="start_date", type="string", format="date", nullable=true, example="2026-04-01"),
     *                 @OA\Property(property="end_date", type="string", format="date", nullable=true, description="Calculée par le backend : estimée avant la génération des matchs, puis date du dernier match. Ignorée si elle est envoyée.", example="2026-12-05"),
     *                 @OA\Property(property="max_teams", type="integer", nullable=true, enum={4, 8, 16, 32}, example=16),
     *                 @OA\Property(property="players_per_team", type="integer", nullable=true, example=11),
     *                 @OA\Property(property="knockout_matches_per_day", type="integer", nullable=true, minimum=1, description="Matchs par jour en phase finale, de 1 à matches_per_day. Null = matches_per_day. Ignoré pour 4 équipes. Verrouillé dès le lancement (422 settings_locked).", example=1),
     *                 @OA\Property(property="has_third_place", type="boolean", description="Petite finale entre les perdants des demies. False par défaut. Ignoré pour 4 équipes. Verrouillé dès le lancement (422 settings_locked).", example=false),
     *                 @OA\Property(property="registration_fee", type="number", nullable=true, example=5000),
     *                 @OA\Property(property="prizes", type="array", @OA\Items(ref="#/components/schemas/Prize")),
     *                 @OA\Property(property="prize_notes", type="string", nullable=true, maxLength=500, example="Trophée : offert par la mairie"),
     *                 @OA\Property(property="prize_description", type="string", nullable=true, deprecated=true, description="Ancien format texte (anciennes versions de l'app). En réponse : généré à partir de prizes + prize_notes. En requête : converti en prizes / prize_notes si prizes est absent.", example="1er: 500 000 FCFA + Trophée | 2e: 250 000 FCFA"),
     *                 @OA\Property(property="age_min", type="integer", nullable=true, example=18),
     *                 @OA\Property(property="age_max", type="integer", nullable=true, example=40),
     *                 @OA\Property(property="poster_image", type="string", format="binary", nullable=true)
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Compétition modifiée avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="object",
     *                 @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                 @OA\Property(property="name", type="string", example="Tournoi Maracana 2026")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=401, description="Non authentifié",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Non authentifié.")
     *         )
     *     ),
     *     @OA\Response(response=403, description="Action non autorisée",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Vous n'êtes pas autorisé à modifier cette compétition.")
     *         )
     *     ),
     *     @OA\Response(response=422, description="Données invalides, ou réglage de phase finale modifié après le lancement",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="code", type="string", example="settings_locked"),
     *             @OA\Property(property="message", type="string", example="Le tournoi est lancé : les réglages de la phase finale ne peuvent plus être modifiés.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Compétition introuvable.")
     *         )
     *     )
     * )
     */
    public function update(UpdateCompetitionRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->update($id, $request->validated());
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Delete(
     *     path="/competitions/{id}",
     *     summary="Supprimer une compétition",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID de la compétition",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Compétition supprimée avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Compétition supprimée avec succès.")
     *         )
     *     ),
     *     @OA\Response(response=401, description="Non authentifié",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Non authentifié.")
     *         )
     *     ),
     *     @OA\Response(response=403, description="Action non autorisée",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Vous n'êtes pas autorisé à supprimer cette compétition.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Compétition introuvable.")
     *         )
     *     )
     * )
     */
    public function destroy(string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->delete($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/{id}/groups",
     *     summary="Groupes et équipes d'une compétition",
     *     tags={"Compétitions"},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID de la compétition",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Groupes de la compétition avec équipes et joueurs",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="string", example="Tournoi Maracana"),
     *             @OA\Property(property="groups", type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                     @OA\Property(property="name", type="string", example="Groupe A"),
     *                     @OA\Property(property="teams", type="array",
     *                         @OA\Items(
     *                             @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                             @OA\Property(property="name", type="string", example="Les Lions 1"),
     *                             @OA\Property(property="logo", type="string", nullable=true, example=null),
     *                             @OA\Property(property="pivot", type="object",
     *                                 @OA\Property(property="played", type="integer", example=3),
     *                                 @OA\Property(property="win", type="integer", example=2),
     *                                 @OA\Property(property="draws", type="integer", example=1),
     *                                 @OA\Property(property="losses", type="integer", example=0),
     *                                 @OA\Property(property="goals_for", type="integer", example=5),
     *                                 @OA\Property(property="goals_against", type="integer", example=2),
     *                                 @OA\Property(property="goal_difference", type="integer", example=3),
     *                                 @OA\Property(property="points", type="integer", example=7)
     *                             ),
     *                             @OA\Property(property="players", type="array",
     *                                 @OA\Items(
     *                                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440002"),
     *                                     @OA\Property(property="full_name", type="string", example="Joueur 1"),
     *                                     @OA\Property(property="birth_date", type="string", format="date", example="2000-01-01"),
     *                                     @OA\Property(property="is_goalkeeper", type="boolean", example=false)
     *                                 )
     *                             )
     *                         )
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Compétition introuvable.")
     *         )
     *     )
     * )
     */
    public function groups(string $id): JsonResponse
    {
        try {
            $competition = \App\Models\Competition::with([
                'groups.teams.players',
            ])->find($id);

            if (!$competition) {
                throw new \Exception('Compétition introuvable.', 404);
            }

            return response()->json([
                'success' => true,
                'competition' => $competition->name,
                'groups' => $competition->groups,
            ], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/{id}/matches",
     *     summary="Programme des matchs d'une compétition groupés par semaine",
     *     tags={"Compétitions"},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID de la compétition",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Programme des matchs par semaine et par jour",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="string", example="Tournoi Maracana"),
     *             @OA\Property(property="programme", type="object",
     *                 @OA\Property(property="1", type="object",
     *                     @OA\Property(property="week", type="string", example="Semaine 1"),
     *                     @OA\Property(property="matches", type="object",
     *                         @OA\Property(property="6", type="array",
     *                             @OA\Items(
     *                                 @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                                 @OA\Property(property="round_type", type="string", enum={"group","round_of_16","quarter","semi","third_place","final"}, example="group"),
     *                                 @OA\Property(property="status", type="string", enum={"scheduled","ongoing","played","postponed"}, example="played"),
     *                                 @OA\Property(property="score", type="object", nullable=true, description="Calculé à partir des buts ; null tant que le match n'a pas commencé",
     *                                     @OA\Property(property="home", type="integer", example=2),
     *                                     @OA\Property(property="away", type="integer", example=1)
     *                                 ),
     *                                 @OA\Property(property="penalties", type="object", nullable=true, description="null sans tirs au but",
     *                                     @OA\Property(property="home", type="integer", example=4),
     *                                     @OA\Property(property="away", type="integer", example=3)
     *                                 ),
     *                                 @OA\Property(property="current_minute", type="integer", nullable=true, description="Seulement pour un match ongoing", example=null),
     *                                 @OA\Property(property="match_date", type="string", format="date", description="Date réelle du match", example="2026-11-07"),
     *                                 @OA\Property(property="week_number", type="integer", example=1),
     *                                 @OA\Property(property="day_of_week", type="integer", example=6, description="0=Dimanche, 6=Samedi"),
     *                                 @OA\Property(property="match_time", type="string", example="10:00:00"),
     *                                 @OA\Property(property="group_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440001"),
     *                                 @OA\Property(property="home_team", type="object",
     *                                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440002"),
     *                                     @OA\Property(property="name", type="string", example="Les Lions 1"),
     *                                     @OA\Property(property="logo", type="string", nullable=true, example=null)
     *                                 ),
     *                                 @OA\Property(property="away_team", type="object",
     *                                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440003"),
     *                                     @OA\Property(property="name", type="string", example="Les Lions 2"),
     *                                     @OA\Property(property="logo", type="string", nullable=true, example=null)
     *                                 ),
     *                                 @OA\Property(property="group", type="object", nullable=true,
     *                                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                                     @OA\Property(property="name", type="string", example="Groupe A")
     *                                 )
     *                             )
     *                         )
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Compétition introuvable.")
     *         )
     *     )
     * )
     */
    public function matches(string $id): JsonResponse
    {
        try {
            $competition = \App\Models\Competition::with([
                'matches' => fn ($q) => $q->orderBy('match_date')->orderBy('match_time'),
                'matches.homeTeam',
                'matches.awayTeam',
                'matches.group',
                'matches.goals:id,match_id,team_id', // score calculé à partir des buts, en une requête
                'matches.result',
            ])->find($id);

            if (!$competition) {
                throw new \Exception('Compétition introuvable.', 404);
            }

            $matchesByWeek = $competition->matches
                ->map(fn ($match) => collect($match->toArray())->except(['goals', 'result'])->all()
                    + \App\Support\MatchPresenter::scoreboard($match))
                ->groupBy('week_number')
                ->map(function ($weekMatches, $weekNumber) {
                    return [
                        'week' => 'Semaine ' . $weekNumber,
                        'matches' => $weekMatches->groupBy('day_of_week'),
                    ];
                });

            return response()->json([
                'success' => true,
                'competition' => $competition->name,
                'programme' => $matchesByWeek,
            ], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/{id}/knockout",
     *     summary="Matchs éliminatoires d'une compétition groupés par tour",
     *     tags={"Compétitions"},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID de la compétition",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Matchs éliminatoires groupés par tour",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="string", example="Tournoi Maracana"),
     *             @OA\Property(property="knockout", type="object",
     *                 @OA\Property(property="semi", type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                         @OA\Property(property="round_type", type="string", example="semi"),
     *                         @OA\Property(property="status", type="string", enum={"scheduled","played"}, example="played"),
     *                         @OA\Property(property="home_team", type="object",
     *                             @OA\Property(property="name", type="string", example="Les Lions 8")
     *                         ),
     *                         @OA\Property(property="away_team", type="object",
     *                             @OA\Property(property="name", type="string", example="Les Lions 3")
     *                         ),
     *                         @OA\Property(property="result", type="object", nullable=true,
     *                             @OA\Property(property="home_score", type="integer", example=2),
     *                             @OA\Property(property="away_score", type="integer", example=1),
     *                             @OA\Property(property="home_penalty_score", type="integer", nullable=true, example=null),
     *                             @OA\Property(property="away_penalty_score", type="integer", nullable=true, example=null)
     *                         )
     *                     )
     *                 ),
     *                 @OA\Property(property="final", type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                         @OA\Property(property="round_type", type="string", example="final"),
     *                         @OA\Property(property="status", type="string", example="played")
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Compétition introuvable.")
     *         )
     *     )
     * )
     */
    public function knockoutMatches(string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->getKnockoutMatches($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/{id}/statistics",
     *     summary="Statistiques d'une compétition",
     *     tags={"Compétitions"},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID de la compétition",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Statistiques de la compétition",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="string", example="Tournoi Maracana"),
     *             @OA\Property(property="top_scorer", type="object", nullable=true,
     *                 @OA\Property(property="player", type="string", example="Joueur 1"),
     *                 @OA\Property(property="team", type="string", example="Les Lions 8"),
     *                 @OA\Property(property="goals", type="integer", example=5)
     *             ),
     *             @OA\Property(property="best_player", type="object", nullable=true,
     *                 @OA\Property(property="player", type="string", example="Joueur 2"),
     *                 @OA\Property(property="team", type="string", example="Les Lions 5"),
     *                 @OA\Property(property="goals", type="integer", example=3),
     *                 @OA\Property(property="yellow_cards", type="integer", example=0),
     *                 @OA\Property(property="red_cards", type="integer", example=0),
     *                 @OA\Property(property="score", type="integer", example=9)
     *             ),
     *             @OA\Property(property="best_goalkeeper", type="object", nullable=true,
     *                 @OA\Property(property="player", type="string", example="Gardien 1"),
     *                 @OA\Property(property="team", type="string", example="Les Lions 3"),
     *                 @OA\Property(property="goals_against", type="integer", example=1)
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Compétition introuvable.")
     *         )
     *     )
     * )
     */
    /**
     * @OA\Get(
     *     path="/competitions/{id}/teams",
     *     summary="Équipes validées d'une compétition (inscriptions approuvées)",
     *     tags={"Compétitions"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Response(
     *         response=200,
     *         description="Liste des équipes approuvées",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="string", example="Tournoi Maracana"),
     *             @OA\Property(property="status", type="string", example="registration_open"),
     *             @OA\Property(property="approved_count", type="integer", example=5),
     *             @OA\Property(property="max_teams", type="integer", enum={4, 8, 16, 32}, example=8),
     *             @OA\Property(property="teams", type="array", @OA\Items(type="object"))
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable")
     * )
     */
    public function approvedTeams(string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->getApprovedTeams($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function statistics(string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->getStatistics($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/{id}/scorers",
     *     summary="Classement des buteurs d'une compétition",
     *     description="Buts décroissants puis nom. Les buts contre son camp et les buts non attribués ne comptent pas. Liste vide si aucun but.",
     *     tags={"Compétitions"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="limit", in="query", required=false, description="Nombre de buteurs (3 par défaut, 50 au maximum)", @OA\Schema(type="integer", minimum=1, maximum=50, default=3)),
     *     @OA\Response(
     *         response=200,
     *         description="Classement",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="scorers", type="array", @OA\Items(
     *                 @OA\Property(property="player", type="object",
     *                     @OA\Property(property="id", type="string", format="uuid"),
     *                     @OA\Property(property="full_name", type="string", example="Ali Traoré")
     *                 ),
     *                 @OA\Property(property="team", type="object",
     *                     @OA\Property(property="id", type="string", format="uuid"),
     *                     @OA\Property(property="name", type="string", example="AS Ouaga"),
     *                     @OA\Property(property="logo", type="string", nullable=true)
     *                 ),
     *                 @OA\Property(property="goals", type="integer", example=7)
     *             ))
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable")
     * )
     */
    public function scorers(Request $request, string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->getScorers($id, $request->query('limit'));
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/competitions/{id}/stats",
     *     summary="Total des cartons de tous les matchs d'une compétition",
     *     tags={"Compétitions"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Response(
     *         response=200,
     *         description="Totaux (0 s'il n'y en a pas)",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="yellow_cards", type="integer", example=12),
     *             @OA\Property(property="red_cards", type="integer", example=1)
     *         )
     *     ),
     *     @OA\Response(response=404, description="Compétition introuvable")
     * )
     */
    public function stats(string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->getStats($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Patch(
     *     path="/competitions/{id}/awards",
     *     summary="Désigner le meilleur joueur et / ou le meilleur gardien (tournoi terminé)",
     *     description="Remplace les valeurs calculées automatiquement à la fin du tournoi. Joueurs inscrits pour ce Maracana ; le meilleur gardien doit être gardien. Le meilleur buteur reste automatique.",
     *     tags={"Centre de match"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         @OA\Property(property="best_player_id", type="string", format="uuid", nullable=true),
     *         @OA\Property(property="best_goalkeeper_id", type="string", format="uuid", nullable=true)
     *     )),
     *     @OA\Response(response=200, description="{ message, awards: { winner, top_scorer, best_player, best_goalkeeper } }"),
     *     @OA\Response(response=403, description="Pas l'organisateur"),
     *     @OA\Response(response=422, description="Tournoi non terminé, joueur non inscrit, gardien invalide")
     * )
     */
    public function updateAwards(UpdateAwardsRequest $request, string $id, CompetitionFinisher $finisher): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$finisher->designateAwards($id, $request->validated())], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/competitions/{id}/publish",
     *     summary="Publier une compétition (draft → registration_open)",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\Response(response=200, description="Compétition publiée",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="object")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Statut invalide"),
     *     @OA\Response(response=403, description="Action non autorisée"),
     *     @OA\Response(response=404, description="Compétition introuvable")
     * )
     */
    public function publish(string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->publish($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/competitions/{id}/poster",
     *     summary="Uploader ou remplacer l'affiche d'une compétition",
     *     tags={"Compétitions"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 required={"poster_image"},
     *                 @OA\Property(property="poster_image", type="string", format="binary")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Affiche mise à jour",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="competition", type="object")
     *         )
     *     ),
     *     @OA\Response(response=403, description="Action non autorisée"),
     *     @OA\Response(response=404, description="Compétition introuvable"),
     *     @OA\Response(response=422, description="Fichier invalide")
     * )
     */
    public function uploadPoster(UploadPosterRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->competitionService->updatePoster($id, $request->file('poster_image'));
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}