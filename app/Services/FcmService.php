<?php

namespace App\Services;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FcmService
{
    private string $projectId;
    private string $credentialsPath;

    public function __construct()
    {
        // Chemin relatif à storage/app, ou absolu (ex. Secret File Render : /etc/secrets/...)
        $credentials = (string) config('services.firebase.credentials', 'firebase-credentials.json');
        $this->credentialsPath = preg_match('#^([a-zA-Z]:)?[\\\\/]#', $credentials) ? $credentials : storage_path('app/' . $credentials);
        $this->projectId       = config('services.firebase.project_id', '');
    }

    public function send(string $fcmToken, string $title, string $body, array $data = []): void
    {
        if (empty($fcmToken) || empty($this->projectId)) {
            return;
        }

        try {
            $accessToken = $this->getAccessToken();
            $response = Http::withToken($accessToken)
                ->post("https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send", self::payload($fcmToken, $title, $body, $data));

            if ($response->failed()) {
                Log::warning('FCM send failed', ['status' => $response->status(), 'body' => $response->body()]);
            } else {
                Log::debug('FCM envoyé', ['type' => $data['type'] ?? null, 'name' => $response->json('name')]);
            }
        } catch (\Throwable $e) {
            Log::error('FCM error: ' . $e->getMessage());
        }
    }

    /**
     * Message FCM HTTP v1, affiché même app fermée : bloc notification, priorité haute
     * et canal Android de l'app ; data (chaînes uniquement) reprend titre et texte,
     * pour l'app quand le bloc notification n'est pas transmis.
     */
    public static function payload(string $fcmToken, string $title, string $body, array $data = []): array
    {
        return [
            'message' => [
                'token'        => $fcmToken,
                'notification' => ['title' => $title, 'body' => $body],
                'android'      => [
                    'priority'     => 'high',
                    'notification' => ['channel_id' => config('services.firebase.android_channel', 'maracana_channel')],
                ],
                'data' => array_map('strval', $data + ['title' => $title, 'body' => $body]),
            ],
        ];
    }

    protected function getAccessToken(): string
    {
        $scopes      = ['https://www.googleapis.com/auth/firebase.messaging'];
        $credentials = new ServiceAccountCredentials($scopes, $this->credentialsPath);
        $token       = $credentials->fetchAuthToken();

        return $token['access_token'];
    }
}
