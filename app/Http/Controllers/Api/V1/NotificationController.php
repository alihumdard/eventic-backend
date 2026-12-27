<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Notifications\InAppNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Notifications\DatabaseNotification;

/** Screen 19: the signed-in user's in-app notifications, by kind, rendered in the request language. */
class NotificationController extends Controller
{
    /** GET /me/notifications?kind=all|booking|event|promo|system */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $kind = in_array($request->query('kind'), InAppNotice::KINDS, true) ? $request->query('kind') : null;
        $ofKind = fn ($q, string $k) => $q->where('data', 'like', '%"kind":"'.$k.'"%');

        $page = $user->notifications()
            ->when($kind, fn ($q) => $ofKind($q, $kind))
            ->paginate(10);

        $counts = ['all' => $user->notifications()->count()];
        foreach (InAppNotice::KINDS as $k) {
            $counts[$k] = $ofKind($user->notifications(), $k)->count();
        }

        return response()->json([
            'data' => $page->getCollection()->map(fn (DatabaseNotification $n) => $this->row($n))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'counts' => $counts,
                'unread' => $user->unreadNotifications()->count(),
            ],
        ]);
    }

    /** POST /me/notifications/{id}/read */
    public function read(Request $request, string $id): JsonResponse
    {
        $n = $request->user()->notifications()->findOrFail($id);
        $n->markAsRead();

        return response()->json(['data' => $this->row($n), 'unread' => $request->user()->unreadNotifications()->count()]);
    }

    /** POST /me/notifications/read-all */
    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }

    /** DELETE /me/notifications/{id} */
    public function destroy(Request $request, string $id): Response
    {
        $request->user()->notifications()->findOrFail($id)->delete();

        return response()->noContent();
    }

    private function row(DatabaseNotification $n): array
    {
        $data = $n->data;

        return [
            'id' => $n->id,
            'kind' => $data['kind'] ?? 'system',
            ...InAppNotice::render($data),
            'url' => $data['url'] ?? null,
            'read' => $n->read_at !== null,
            'created_at' => $n->created_at->toIso8601String(),
        ];
    }
}
