<?php

namespace App\Http\Controllers;

use App\Models\GameMatch;
use Illuminate\Http\JsonResponse;
use App\Http\Requests\Matches\AddCardRequest;
use App\Http\Requests\Matches\AddGoalRequest;
use App\Http\Requests\Matches\StoreMatchEventRequest;
use App\Http\Requests\Matches\SubmitMatchResultRequest;
use App\Services\MatchCenterService;
use App\Services\MatchService;

/**
 * @OA\Tag(name="Matchs", description="Gestion des matchs")
 */
class MatchController extends Controller
{
    public function __construct(
        protected MatchService $matchService,
        protected MatchCenterService $center
    ) {}

    /**
     * @OA\Get(
     *     path="/matches",
     *     summary="Lister tous les matchs",
     *     tags={"Matchs"},
     *     @OA\Response(
     *         response=200,
     *         description="Liste de tous les matchs",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="matches", type="array",
     *                 @OA\Items(
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                     @OA\Property(property="competition_id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                     @OA\Property(property="group_id", type="string", format="uuid", nullable=true, example=null, description="Null pour les matchs éliminatoires"),
     *                     @OA\Property(property="round_type", type="string", enum={"group","round_of_16","quarter","semi","third_place","final"}, example="group"),
     *                     @OA\Property(property="status", type="string", enum={"scheduled","played"}, example="scheduled"),
     *                     @OA\Property(property="match_date", type="string", format="date", nullable=true, description="Date réelle du match", example="2026-11-07"),
     *                     @OA\Property(property="week_number", type="integer", nullable=true, example=1),
     *                     @OA\Property(property="day_of_week", type="integer", nullable=true, example=6, description="0=Dimanche, 6=Samedi"),
     *                     @OA\Property(property="match_time", type="string", nullable=true, example="10:00:00"),
     *                     @OA\Property(property="competition", type="object",
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                         @OA\Property(property="name", type="string", example="Tournoi Maracana"),
     *                         @OA\Property(property="status", type="string", example="ongoing")
     *                     ),
     *                     @OA\Property(property="group", type="object", nullable=true,
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440002"),
     *                         @OA\Property(property="name", type="string", example="Groupe A")
     *                     ),
     *                     @OA\Property(property="home_team", type="object",
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440003"),
     *                         @OA\Property(property="name", type="string", example="Les Lions 1"),
     *                         @OA\Property(property="logo", type="string", nullable=true, example=null)
     *                     ),
     *                     @OA\Property(property="away_team", type="object",
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440004"),
     *                         @OA\Property(property="name", type="string", example="Les Lions 2"),
     *                         @OA\Property(property="logo", type="string", nullable=true, example=null)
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
            $matches = GameMatch::with([
                'competition',
                'group',
                'homeTeam',
                'awayTeam',
            ])->orderBy('match_date')->orderBy('match_time')->get();

            return response()->json(['success' => true, 'matches' => $matches], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/matches/{id}",
     *     summary="Détail d'un match avec buts et cartons",
     *     tags={"Matchs"},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID du match",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Détail du match",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="match", type="object",
     *                 @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                 @OA\Property(property="competition_id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                 @OA\Property(property="group_id", type="string", format="uuid", nullable=true, example=null, description="Null pour les matchs éliminatoires"),
     *                 @OA\Property(property="round_type", type="string", enum={"group","round_of_16","quarter","semi","third_place","final"}, example="final"),
     *                 @OA\Property(property="status", type="string", enum={"scheduled","played"}, example="played"),
     *                 @OA\Property(property="match_date", type="string", format="date", nullable=true, description="Date réelle du match", example="2026-11-07"),
     *                 @OA\Property(property="week_number", type="integer", nullable=true, example=5),
     *                 @OA\Property(property="day_of_week", type="integer", nullable=true, example=6, description="0=Dimanche, 6=Samedi"),
     *                 @OA\Property(property="match_time", type="string", nullable=true, example="10:00:00"),
     *                 @OA\Property(property="competition", type="object",
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001"),
     *                     @OA\Property(property="name", type="string", example="Tournoi Maracana"),
     *                     @OA\Property(property="status", type="string", example="finished"),
     *                     @OA\Property(property="winner_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440002"),
     *                     @OA\Property(property="top_scorer_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440003"),
     *                     @OA\Property(property="best_player_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440004"),
     *                     @OA\Property(property="best_goalkeeper_id", type="string", format="uuid", nullable=true, example="550e8400-e29b-41d4-a716-446655440005")
     *                 ),
     *                 @OA\Property(property="group", type="object", nullable=true,
     *                     @OA\Property(property="id", type="string", format="uuid", example=null),
     *                     @OA\Property(property="name", type="string", example=null)
     *                 ),
     *                 @OA\Property(property="home_team", type="object",
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440002"),
     *                     @OA\Property(property="name", type="string", example="Les Lions 8"),
     *                     @OA\Property(property="logo", type="string", nullable=true, example=null)
     *                 ),
     *                 @OA\Property(property="away_team", type="object",
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440003"),
     *                     @OA\Property(property="name", type="string", example="Les Lions 2"),
     *                     @OA\Property(property="logo", type="string", nullable=true, example=null)
     *                 ),
     *                 @OA\Property(property="result", type="object", nullable=true,
     *                     @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440006"),
     *                     @OA\Property(property="home_score", type="integer", example=2),
     *                     @OA\Property(property="away_score", type="integer", example=1),
     *                     @OA\Property(property="home_penalty_score", type="integer", nullable=true, example=null, description="Null si pas de tirs au but"),
     *                     @OA\Property(property="away_penalty_score", type="integer", nullable=true, example=null, description="Null si pas de tirs au but")
     *                 ),
     *                 @OA\Property(property="goals", type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440007"),
     *                         @OA\Property(property="minute", type="integer", example=23),
     *                         @OA\Property(property="player", type="object",
     *                             @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440008"),
     *                             @OA\Property(property="full_name", type="string", example="Joueur 1"),
     *                             @OA\Property(property="is_goalkeeper", type="boolean", example=false)
     *                         )
     *                     )
     *                 ),
     *                 @OA\Property(property="cards", type="array",
     *                     @OA\Items(
     *                         @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440009"),
     *                         @OA\Property(property="card_type", type="string", enum={"yellow","red"}, example="yellow"),
     *                         @OA\Property(property="minute", type="integer", example=60),
     *                         @OA\Property(property="player", type="object",
     *                             @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440010"),
     *                             @OA\Property(property="full_name", type="string", example="Joueur 2"),
     *                             @OA\Property(property="is_goalkeeper", type="boolean", example=false)
     *                         )
     *                     )
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=404, description="Match introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Match introuvable.")
     *         )
     *     )
     * )
     */
    public function show(string $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->center->show($id)], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/matches/{id}/goals",
     *     summary="Ajouter un but à un match",
     *     description="Enregistre un but pour un joueur. Seul l'organisateur peut saisir les buts. Le match doit être en cours (non clôturé).",
     *     tags={"Matchs"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID du match",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"player_id","minute"},
     *             @OA\Property(property="player_id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001", description="UUID du joueur qui a marqué"),
     *             @OA\Property(property="minute", type="integer", minimum=1, maximum=120, example=23, description="Minute du but (1-120)")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="But ajouté avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="But ajouté avec succès."),
     *             @OA\Property(property="scorer", type="string", example="Joueur 1"),
     *             @OA\Property(property="minute", type="integer", example=23),
     *             @OA\Property(property="result", type="object",
     *                 @OA\Property(property="home_score", type="integer", example=1),
     *                 @OA\Property(property="away_score", type="integer", example=0),
     *                 @OA\Property(property="home_penalty_score", type="integer", nullable=true, example=null),
     *                 @OA\Property(property="away_penalty_score", type="integer", nullable=true, example=null)
     *             )
     *         )
     *     ),
     *     @OA\Response(response=400, description="Match déjà clôturé ou joueur non membre du match",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Ce match est déjà clôturé.")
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
     *             @OA\Property(property="message", type="string", example="Vous n'êtes pas l'organisateur de cette compétition.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Match ou joueur introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Joueur introuvable.")
     *         )
     *     )
     * )
     */
    public function addGoal(AddGoalRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->matchService->addGoal($id, $request->validated());
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/matches/{id}/cards",
     *     summary="Ajouter un carton à un joueur",
     *     description="Enregistre un carton jaune ou rouge pour un joueur. Seul l'organisateur peut saisir les cartons. Un joueur ne peut pas recevoir deux cartons rouges.",
     *     tags={"Matchs"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID du match",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"player_id","card_type","minute"},
     *             @OA\Property(property="player_id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440001", description="UUID du joueur qui reçoit le carton"),
     *             @OA\Property(property="card_type", type="string", enum={"yellow","red"}, example="yellow", description="Type de carton : yellow ou red"),
     *             @OA\Property(property="minute", type="integer", minimum=1, maximum=120, example=45, description="Minute du carton (1-120)")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Carton ajouté avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Carton ajouté avec succès."),
     *             @OA\Property(property="player", type="string", example="Joueur 1"),
     *             @OA\Property(property="card_type", type="string", example="yellow"),
     *             @OA\Property(property="minute", type="integer", example=45)
     *         )
     *     ),
     *     @OA\Response(response=400, description="Match clôturé ou double carton rouge",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Ce joueur a déjà reçu un carton rouge dans ce match.")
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
     *             @OA\Property(property="message", type="string", example="Vous n'êtes pas l'organisateur de cette compétition.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Match ou joueur introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Joueur introuvable.")
     *         )
     *     )
     * )
     */
    public function addCard(AddCardRequest $request, string $id): JsonResponse
    {
        try {
            $result = $this->matchService->addCard($id, $request->validated());
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/matches/{id}/close",
     *     summary="Clôturer un match",
     *     description="Clôture un match et met à jour le classement du groupe. Seul l'organisateur peut clôturer un match. Tous les matchs de la semaine précédente doivent être clôturés. Si c'est la finale, la compétition passe en 'finished' et les awards sont attribués.",
     *     tags={"Matchs"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="id", in="path", required=true,
     *         description="UUID du match",
     *         @OA\Schema(type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Match clôturé avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Match clôturé avec succès."),
     *             @OA\Property(property="home_team", type="string", example="Les Lions 8"),
     *             @OA\Property(property="away_team", type="string", example="Les Lions 3"),
     *             @OA\Property(property="home_score", type="integer", example=2),
     *             @OA\Property(property="away_score", type="integer", example=1),
     *             @OA\Property(property="result", type="string", enum={"Victoire domicile","Victoire extérieur","Match nul"}, example="Victoire domicile")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Match déjà clôturé ou semaine précédente non complète",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Tous les matchs de la semaine précédente doivent être clôturés.")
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
     *             @OA\Property(property="message", type="string", example="Vous n'êtes pas l'organisateur de cette compétition.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Match introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Match introuvable.")
     *         )
     *     )
     * )
     */
    public function closeMatch(string $id): JsonResponse
    {
        try {
            $result = $this->matchService->closeMatch($id);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Put(
     *     path="/matches/{id}/result",
     *     summary="Saisir le résultat complet d'un match en une fois (match non suivi en direct, ou correction)",
     *     description="Remplace tous les buts, cartons et tirs au but du match. home_score / away_score doivent correspondre aux buts envoyés (sinon 422). Match programmé ou en cours : enregistré puis clôturé (classement, tour suivant, push match_result) ; réponse de /close + match. Match terminé : correction (mêmes règles que /events, traçabilité, push result_corrected) ; réponse { message, next_step, match }.",
     *     tags={"Centre de match"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"home_score", "away_score", "goals"},
     *         @OA\Property(property="home_score", type="integer", example=2),
     *         @OA\Property(property="away_score", type="integer", example=1),
     *         @OA\Property(property="goals", type="array", @OA\Items(
     *             @OA\Property(property="team_id", type="string", format="uuid", nullable=true, description="Équipe créditée ; obligatoire pour un but non attribué"),
     *             @OA\Property(property="player_id", type="string", format="uuid", nullable=true),
     *             @OA\Property(property="own_goal", type="boolean", example=false),
     *             @OA\Property(property="minute", type="integer", nullable=true)
     *         )),
     *         @OA\Property(property="cards", type="array", @OA\Items(
     *             @OA\Property(property="player_id", type="string", format="uuid"),
     *             @OA\Property(property="type", type="string", enum={"yellow_card", "red_card"}),
     *             @OA\Property(property="minute", type="integer", nullable=true)
     *         )),
     *         @OA\Property(property="home_penalty", type="integer", nullable=true, example=null),
     *         @OA\Property(property="away_penalty", type="integer", nullable=true, example=null)
     *     )),
     *     @OA\Response(response=200, description="Résultat enregistré ou corrigé"),
     *     @OA\Response(response=403, description="Pas l'organisateur"),
     *     @OA\Response(response=422, description="Match pas encore joué (code match_not_played_yet, si match_date est après aujourd'hui), score différent des buts, joueur non inscrit, tirs au but invalides, correction refusée…")
     * )
     */
    public function submitResult(SubmitMatchResultRequest $request, string $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->matchService->submitResult($id, $request->validated())], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/matches/{id}/start",
     *     summary="Démarrer un match (chronomètre continu)",
     *     description="scheduled → ongoing, started_at = maintenant. Compétition ongoing obligatoire. Renvoie le match complet.",
     *     tags={"Centre de match"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Response(response=200, description="Match démarré"),
     *     @OA\Response(response=403, description="Pas l'organisateur"),
     *     @OA\Response(response=422, description="Compétition non démarrée, match déjà commencé ou terminé")
     * )
     */
    public function start(string $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->center->start($id)], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/matches/{id}/events",
     *     summary="Ajouter un but ou un carton (en direct, ou correction d'un match terminé)",
     *     description="player_id (joueur inscrit pour ce Maracana) ou team_id seul pour un but non attribué ; minute calculée depuis started_at si absente ; own_goal : le but compte pour l'adversaire du joueur. Sur un match terminé : correction (règles, traçabilité, notification result_corrected).",
     *     tags={"Centre de match"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"type"},
     *         @OA\Property(property="type", type="string", enum={"goal", "yellow_card", "red_card"}),
     *         @OA\Property(property="player_id", type="string", format="uuid", nullable=true),
     *         @OA\Property(property="team_id", type="string", format="uuid", nullable=true),
     *         @OA\Property(property="minute", type="integer", nullable=true, example=23),
     *         @OA\Property(property="own_goal", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=201, description="Événement ajouté : { message, event, match }"),
     *     @OA\Response(response=403, description="Pas l'organisateur"),
     *     @OA\Response(response=422, description="Match pas commencé, joueur non inscrit, correction refusée…")
     * )
     */
    public function storeEvent(StoreMatchEventRequest $request, string $id): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->center->addEvent($id, $request->validated())], 201);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Delete(
     *     path="/matches/{id}/events/{eventId}",
     *     summary="Supprimer un but ou un carton (erreur de saisie, ou correction d'un match terminé)",
     *     tags={"Centre de match"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="eventId", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\Response(response=200, description="Événement supprimé : { message, event, match }"),
     *     @OA\Response(response=404, description="Événement introuvable pour ce match"),
     *     @OA\Response(response=422, description="Correction refusée")
     * )
     */
    public function destroyEvent(string $id, string $eventId): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->center->removeEvent($id, $eventId)], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/organizer/matches/today",
     *     summary="Matchs du jour de l'organisateur (tous ses Maracanas), en cours d'abord puis par heure",
     *     tags={"Centre de match"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="{ date, matches: [...] }")
     * )
     */
    public function today(): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$this->center->todayForOrganizer()], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Patch(
     *     path="/matches/{id}/schedule",
     *     summary="Reprogrammer un match reporté (organisateur)",
     *     description="Seul un match au statut postponed (reporté par l'équipe Top Maracana) peut recevoir une nouvelle date. Les capitaines sont prévenus.",
     *     tags={"Matchs"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"match_date", "match_time"},
     *         @OA\Property(property="match_date", type="string", format="date", example="2026-12-05"),
     *         @OA\Property(property="match_time", type="string", example="16:00")
     *     )),
     *     @OA\Response(response=200, description="{ success, message, match }"),
     *     @OA\Response(response=422, description="validation_failed (match pas reporté, date passée…), competition_suspended")
     * )
     */
    public function reschedule(\Illuminate\Http\Request $request, string $id): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'match_date' => 'required|date_format:Y-m-d',
            'match_time' => 'required|date_format:H:i',
        ], [
            'match_date.required' => 'La date est obligatoire.',
            'match_time.required' => 'L\'heure est obligatoire.',
        ]);

        try {
            $match = app(\App\Services\MatchCenterService::class)->findForOrganizer($id);
            app(\App\Services\Admin\CompetitionOperations::class)->reschedule($request->user(), $match, $data['match_date'], $data['match_time']);

            return response()->json(['success' => true, 'message' => 'Match reprogrammé.',
                'match' => \App\Support\MatchPresenter::detail($match->fresh(\App\Support\MatchPresenter::RELATIONS))]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
