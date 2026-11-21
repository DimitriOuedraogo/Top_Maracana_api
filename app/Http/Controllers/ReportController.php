<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @OA\Tag(name="Signalements", description="Signaler un Maracana ou une équipe à l'équipe Top Maracana")
 */
class ReportController extends Controller
{
    public function __construct(
        private ReportService $reports
    ) {
    }

    /**
     * @OA\Post(
     *     path="/competitions/{id}/reports",
     *     summary="Signaler un Maracana",
     *     tags={"Signalements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"reason"},
     *         @OA\Property(property="reason", type="string", enum={"fake","fraud","behaviour","inappropriate","other"}, example="fraud"),
     *         @OA\Property(property="message", type="string", nullable=true, maxLength=500, example="L'organisateur ne répond plus après le paiement.")
     *     )),
     *     @OA\Response(response=201, description="{ success, message }"),
     *     @OA\Response(response=409, description="already_reported : signalement déjà ouvert"),
     *     @OA\Response(response=422, description="validation_failed, cannot_report_own")
     * )
     */
    public function competition(Request $request, string $id): JsonResponse
    {
        return $this->store($request, fn (array $data) => $this->reports->reportCompetition($request->user(), $id, $data['reason'], $data['message'] ?? null));
    }

    /**
     * @OA\Post(
     *     path="/teams/{id}/reports",
     *     summary="Signaler une équipe",
     *     tags={"Signalements"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"reason"},
     *         @OA\Property(property="reason", type="string", enum={"fake","fraud","behaviour","inappropriate","other"}),
     *         @OA\Property(property="message", type="string", nullable=true, maxLength=500)
     *     )),
     *     @OA\Response(response=201, description="{ success, message }"),
     *     @OA\Response(response=409, description="already_reported"),
     *     @OA\Response(response=422, description="validation_failed, cannot_report_own")
     * )
     */
    public function team(Request $request, string $id): JsonResponse
    {
        return $this->store($request, fn (array $data) => $this->reports->reportTeam($request->user(), $id, $data['reason'], $data['message'] ?? null));
    }

    private function store(Request $request, callable $create): JsonResponse
    {
        $data = $request->validate([
            'reason'  => 'required|in:' . implode(',', array_keys(Report::REASONS)),
            'message' => 'nullable|string|max:500',
        ], [
            'reason.required' => 'Choisis un motif.',
            'reason.in'       => 'Motif invalide.',
            'message.max'     => 'Le message ne peut pas dépasser 500 caractères.',
        ]);

        try {
            $create($data);

            return response()->json(['success' => true, 'message' => 'Merci, ton signalement a été transmis à l\'équipe Top Maracana.'], 201);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
