<?php

namespace App\Http\Controllers;

use App\Enums\NotificationType;
use App\Models\UserNotification;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushActionController extends Controller
{
    /** Bouton « Marquer comme lu » d'une notification. L'accès est protégé par la signature du lien (voir routes/push.php). */
    public function read(int $id): JsonResponse
    {
        $notification = UserNotification::find($id);

        if (! $notification) {
            return response()->json(['unread' => 0]);
        }

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return response()->json([
            'unread' => UserNotification::where('user_id', $notification->user_id)->whereNull('read_at')->count(),
        ]);
    }

    /** Notification de test envoyée quelques secondes plus tard : le temps de quitter l'application ou de verrouiller l'écran. */
    public function delayedTest(Request $request, NotificationService $notifications): JsonResponse
    {
        $data = $request->validate(['delay' => ['nullable', 'integer', 'between:5,60']]);
        $delay = (int) ($data['delay'] ?? 15);

        $notification = $notifications->notify(
            $request->user(),
            NotificationType::Test,
            'Notification de test',
            'Si vous voyez cette bannière au-dessus d\'une autre application, tout fonctionne.',
            null,
            [],
            null,
            false,
            null,
            $delay,
        );

        return response()->json(['data' => ['id' => $notification?->id, 'delay' => $delay]], 201);
    }
}