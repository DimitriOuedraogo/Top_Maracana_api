<?php

namespace App\Services;

use App\Events\NotificationReceived;
use App\Models\AppNotification;
use Illuminate\Support\Facades\Auth;

class NotificationService
{
    public function create(string $userId, string $type, string $title, string $body, array $data, string $broadcastChannel): AppNotification
    {
        $notification = AppNotification::create([
            'user_id' => $userId,
            'type'    => $type,
            'title'   => $title,
            'body'    => $body,
            'data'    => $data,
        ]);

        broadcast(new NotificationReceived($notification, $broadcastChannel))->toOthers();

        // Décisions de validation et de l'équipe Top Maracana : aussi par e-mail, si l'adresse est vérifiée
        try {
            app(UserMailer::class)->notification($notification);
        } catch (\Throwable $e) {
            report($e);
        }

        return $notification;
    }

    /**
     * Notifications de l'utilisateur, les plus récentes d'abord.
     * `notifications` reste un tableau (compatible avec les anciennes versions de l'app),
     * la pagination est décrite dans `meta`.
     */
    public function listForUser(int $page = 1, int $perPage = 30, bool $unreadOnly = false): array
    {
        $paginator = AppNotification::where('user_id', Auth::id())
            ->when($unreadOnly, fn ($query) => $query->unread())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'notifications' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
                'has_more'     => $paginator->hasMorePages(),
            ],
        ];
    }

    public function delete(string $id): array
    {
        AppNotification::where('user_id', Auth::id())->findOrFail($id)->delete();

        return ['message' => 'Notification supprimée.'];
    }

    public function unreadCount(): array
    {
        $count = AppNotification::where('user_id', Auth::id())
            ->unread()
            ->count();

        return ['count' => $count];
    }

    public function markRead(string $id): array
    {
        $notification = AppNotification::where('user_id', Auth::id())->findOrFail($id);

        if (!$notification->read_at) {
            $notification->update(['read_at' => now()]);
        }

        return ['notification' => $notification->fresh()];
    }

    public function markAllRead(): array
    {
        $updated = AppNotification::where('user_id', Auth::id())
            ->unread()
            ->update(['read_at' => now()]);

        return ['updated' => $updated];
    }
}
