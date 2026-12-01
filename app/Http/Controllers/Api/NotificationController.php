<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Press\NotificationFeed;
use Illuminate\Http\Request;

/**
 * EA-4 E-02: the header's notification centre. Every query starts from the signed-in person's own notifications, so
 * another person's notification is a 404 whatever id is sent.
 */
class NotificationController extends Controller
{
    /** @return array<string, mixed> */
    public function index(Request $request): array
    {
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();

        $page = $user->notifications()->latest()->paginate($data['per_page'] ?? 20);

        return [
            'data' => NotificationFeed::present($user, $page->getCollection()),
            'unread' => NotificationFeed::unread($user),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }

    /** @return array{unread: int} */
    public function count(Request $request): array
    {
        return ['unread' => NotificationFeed::unread($request->user())];
    }

    /** @return array{unread: int} */
    public function read(Request $request, string $notification): array
    {
        $user = $request->user();
        $user->notifications()->whereKey($notification)->firstOrFail()->markAsRead();

        return ['unread' => NotificationFeed::unread($user)];
    }

    /** @return array{unread: int} */
    public function readAll(Request $request): array
    {
        $user = $request->user();
        $user->unreadNotifications()->update(['read_at' => now()]);

        return ['unread' => 0];
    }
}
