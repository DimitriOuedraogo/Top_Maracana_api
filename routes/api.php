<?php

use App\Http\Controllers\AccountEmailController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SecurityController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CompetitionController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\MatchController;
use App\Http\Controllers\KnockoutController;
// ── Auth ──────────────────────────────────────────────────────
Route::prefix('auth')->group(function () {

    // Limites définies dans AppServiceProvider::configureAuthRateLimits (réponse 429 au-delà)
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-sms');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('/verify-phone', [AuthController::class, 'verifyPhone'])->middleware('throttle:auth-code');
    Route::post('/resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:auth-sms');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-sms');
    Route::post('/verify-reset-code', [AuthController::class, 'verifyResetCode'])->middleware('throttle:auth-code');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-code');
    Route::post('/biometric', [SecurityController::class, 'biometric'])->middleware('throttle:auth-biometric');

    Route::middleware('auth:api')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::patch('/device-token', [AuthController::class, 'updateDeviceToken']);

        // Code secret (code actuel ou code SMS vérifié : limités par compte)
        Route::post('/pin', [SecurityController::class, 'storePin'])->middleware('throttle:auth-secure');
        Route::post('/pin/forgot', [SecurityController::class, 'forgotPin'])->middleware('throttle:auth-secure-sms');
        Route::post('/pin/reset', [SecurityController::class, 'resetPin'])->middleware('throttle:auth-secure');
        Route::delete('/devices/current', [SecurityController::class, 'destroyCurrentDevice']);

        // Empreinte : activée sur un téléphone avec le code secret (X-Confirm-Pin), retirée sans
        Route::post('/biometric/enable', [SecurityController::class, 'enableBiometric'])->middleware('throttle:auth-secure');
        Route::delete('/biometric', [SecurityController::class, 'disableBiometric']);

        // E-mail facultatif (Mon profil) : code envoyé à l'adresse, vérification, retrait
        Route::post('/email', [AccountEmailController::class, 'store'])->middleware('throttle:auth-email');
        Route::post('/email/resend', [AccountEmailController::class, 'resend'])->middleware('throttle:auth-email');
        Route::post('/email/verify', [AccountEmailController::class, 'verify'])->middleware('throttle:auth-email');
        Route::delete('/email', [AccountEmailController::class, 'destroy']);
    });
});

// ── Compétitions ──────────────────────────────────────────────

Route::middleware('auth:api')->group(function () {
    Route::get('/competitions/my', [CompetitionController::class, 'myCompetitions']);
    Route::post('/competitions', [CompetitionController::class, 'store']);
    Route::post('/competitions/{id}', [CompetitionController::class, 'update']);
    Route::get('/competitions/{id}/knockout', [CompetitionController::class, 'knockoutMatches']);
    Route::post('/competitions/{id}/publish', [CompetitionController::class, 'publish']);
    Route::post('/competitions/{id}/poster', [CompetitionController::class, 'uploadPoster']);
    Route::delete('/competitions/{id}/poster', [CompetitionController::class, 'deletePoster']);
    // Validation par l'admin : formulaire par étapes, envoi, retrait de la demande
    Route::put('/competitions/{id}/steps/{step}', [CompetitionController::class, 'saveStep'])->whereIn('step', ['1', '2', '3']);
    Route::post('/competitions/{id}/submit', [CompetitionController::class, 'submit']);
    Route::post('/competitions/{id}/withdraw', [CompetitionController::class, 'withdraw']);
    // Code secret exigé seulement une fois le Maracana publié (brouillon, en attente, échoué : rien en jeu)
    Route::delete('/competitions/{id}', [CompetitionController::class, 'destroy'])->middleware('confirm.competition');
});

Route::get('/competitions', [CompetitionController::class, 'index']);
Route::get('/competitions/{id}', [CompetitionController::class, 'show']);
Route::get('/competitions/{id}/groups', [CompetitionController::class, 'groups']);
Route::get('/competitions/{id}/matches', [CompetitionController::class, 'matches']);
Route::get('/competitions/{id}/statistics', [CompetitionController::class, 'statistics']);
Route::get('/competitions/{id}/scorers', [CompetitionController::class, 'scorers']);
Route::get('/competitions/{id}/stats', [CompetitionController::class, 'stats']);
Route::get('/competitions/{id}/teams', [CompetitionController::class, 'approvedTeams']);


// ── Équipes ──────────────────────────────────────────────
Route::middleware('auth:api')->group(function () {
    Route::get('/teams/my', [TeamController::class, 'myTeams']);
    Route::get('/teams/{id}/stats', [TeamController::class, 'stats']);
    Route::post('/teams', [TeamController::class, 'store']);
    Route::post('/teams/{id}', [TeamController::class, 'update']);
    Route::delete('/teams/{id}', [TeamController::class, 'destroy']);
});

Route::get('/teams', [TeamController::class, 'index']);
Route::get('/teams/{id}', [TeamController::class, 'show']);

// ── Groupes ───────────────────────────────────────────────
Route::get('/groups', [GroupController::class, 'index']);
Route::get('/groups/{id}', [GroupController::class, 'show']);
Route::get('/groups/{id}/matches', [GroupController::class, 'matches']);

// ── Matchs ────────────────────────────────────────────────
Route::get('/matches', [MatchController::class, 'index']);
Route::get('/matches/{id}', [MatchController::class, 'show']);

Route::middleware('auth:api')->group(function () {
    Route::post('/matches/{id}/goals', [MatchController::class, 'addGoal'])->middleware('confirm');
    Route::post('/matches/{id}/cards', [MatchController::class, 'addCard'])->middleware('confirm');
    Route::post('/matches/{id}/close', [MatchController::class, 'closeMatch'])->middleware('confirm');

    // Centre de match (organisateur)
    Route::post('/matches/{id}/start', [MatchController::class, 'start'])->middleware('confirm');
    Route::post('/matches/{id}/events', [MatchController::class, 'storeEvent'])->middleware('confirm');
    Route::delete('/matches/{id}/events/{eventId}', [MatchController::class, 'destroyEvent'])->middleware('confirm');
    Route::put('/matches/{id}/result', [MatchController::class, 'submitResult'])->middleware('confirm');
    // Nouvelle date d'un match reporté par l'équipe Top Maracana
    Route::patch('/matches/{id}/schedule', [MatchController::class, 'reschedule'])->middleware('confirm');
    Route::get('/organizer/matches/today', [MatchController::class, 'today']);
    Route::patch('/competitions/{id}/awards', [CompetitionController::class, 'updateAwards'])->middleware('confirm');
    Route::post('/matches/{id}/penalties', [KnockoutController::class, 'addPenalties'])->middleware('confirm');

});

Route::middleware('auth:api')->group(function () {
    // ── Knockout ──────────────────────────────────────────────
    Route::post('/competitions/{id}/generate-knockout', [KnockoutController::class, 'generateKnockout']);
    Route::post('/competitions/{id}/next-round', [KnockoutController::class, 'generateNextRound']);
});

// ── Inscriptions ──────────────────────────────────────────
Route::middleware('auth:api')->group(function () {
    Route::post('/competitions/{id}/register', [RegistrationController::class, 'register']);
    Route::get('/competitions/{id}/registrations', [RegistrationController::class, 'index']);
    Route::patch('/registrations/{id}/approve', [RegistrationController::class, 'approve'])->middleware('confirm');
    Route::patch('/registrations/{id}/reject', [RegistrationController::class, 'reject'])->middleware('confirm');
});

// ── Signalements ──────────────────────────────────────────
Route::middleware(['auth:api', 'throttle:10,60'])->group(function () {
    Route::post('/competitions/{id}/reports', [\App\Http\Controllers\ReportController::class, 'competition']);
    Route::post('/teams/{id}/reports', [\App\Http\Controllers\ReportController::class, 'team']);
});

// ── Notifications ─────────────────────────────────────────
Route::middleware('auth:api')->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::delete('/notifications/{id}', [NotificationController::class, 'destroy']);
});

Route::get('/ping', function () {
    return response()->json(['status' => 'ok', 'message' => 'App is alive!']);
});