<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\NotificationIndexRequest;
use App\Http\Resources\NotificationResource;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

// The same endpoints for customers and staff: everyone only ever sees their OWN notifications.
class NotificationController extends Controller
{
    public function __construct(private NotificationService $notifications) {}

    // GET /api/v1/notifications?unread=1&per_page=5
    // A page of notifications, newest first, plus meta.unread_count for the bell badge.
    public function index(NotificationIndexRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $page = $this->notifications->listFor(
            $user,
            $request->boolean('unread'),
            $request->integer('per_page', 15),
        );

        return NotificationResource::collection($page)
            ->additional(['meta' => ['unread_count' => $this->notifications->unreadCount($user)]]);
    }

    // POST /api/v1/notifications/{id}/read
    public function markRead(Request $request, string $id): JsonResponse
    {
        $notification = $this->notifications->markRead($request->user(), $id);

        return response()->json([
            'data' => new NotificationResource($notification),
            'meta' => ['unread_count' => $this->notifications->unreadCount($request->user())],
        ]);
    }

    // POST /api/v1/notifications/read-all
    public function markAllRead(Request $request): JsonResponse
    {
        $changed = $this->notifications->markAllRead($request->user());

        return response()->json([
            'data' => ['marked' => $changed],
            'meta' => ['unread_count' => 0],
        ]);
    }
}
