<?php

namespace App\Http\Controllers;

use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(private NotificationService $notificationService) {}

    public function index(Request $request): JsonResponse
    {
        $query = $request->validate([
            'page'     => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|between:1,100',
            'unread'   => 'sometimes|boolean',
        ]);

        $result = $this->notificationService->listForUser(
            (int) ($query['page'] ?? 1),
            (int) ($query['per_page'] ?? 30),
            $request->boolean('unread')
        );

        return response()->json(['success' => true, ...$result]);
    }

    public function destroy(string $id): JsonResponse
    {
        $result = $this->notificationService->delete($id);
        return response()->json(['success' => true, ...$result]);
    }

    public function unreadCount(): JsonResponse
    {
        $result = $this->notificationService->unreadCount();
        return response()->json(['success' => true, ...$result]);
    }

    public function markRead(string $id): JsonResponse
    {
        $result = $this->notificationService->markRead($id);
        return response()->json(['success' => true, ...$result]);
    }

    public function markAllRead(): JsonResponse
    {
        $result = $this->notificationService->markAllRead();
        return response()->json(['success' => true, ...$result]);
    }
}
