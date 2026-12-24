<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\UserNotification;
use App\Services\HierarchyService;
use App\Services\NotificationService;
use App\Services\PushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NotificationController extends ApiController
{
    public function index(Request $request, HierarchyService $hierarchy): JsonResponse
    {
        $data = $request->validate([
            'unread' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $user = $request->user();

        $page = UserNotification::where('user_id', $user->id)
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->with('task.assignee')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));

        $items = $page->getCollection()->map(function (UserNotification $n) use ($user, $hierarchy) {
            // Une tâche qu'on ne peut plus voir (partage retiré...) ne doit pas fuiter par ses notifications
            $hidden = $n->task !== null && ! $hierarchy->canViewTaskDetails($user, $n->task);

            return [
                'id' => $n->id,
                'type' => $n->type,
                'type_label' => NotificationType::tryFrom($n->type)?->label() ?? $n->type,
                'title' => $hidden ? 'Notification' : $n->title,
                'body' => $hidden ? null : $n->body,
                'task_id' => $hidden ? null : $n->task_id,
                'event_id' => $n->event_id,
                'data' => $hidden ? null : $n->data,
                'read' => $n->read_at !== null,
                'read_at' => $this->presenter()->iso($n->read_at),
                'created_at' => $this->presenter()->iso($n->created_at),
            ];
        })->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'unread_count' => UserNotification::where('user_id', $user->id)->whereNull('read_at')->count(),
            ],
        ]);
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        UserNotification::where('user_id', $request->user()->id)->where('id', $id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['ok' => true]]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $count = UserNotification::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['marked' => $count]]);
    }

    public function pushKey(PushService $push): JsonResponse
    {
        return response()->json(['data' => [
            'configured' => $push->isConfigured(),
            'public_key' => config('push.vapid.public_key'),
        ]]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url', 'starts_with:https://', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', 'in:aes128gcm,aesgcm'],
        ]);

        // Le serveur enverra des requêtes à cette adresse : seuls les services des navigateurs sont acceptés
        $host = strtolower((string) parse_url($data['endpoint'], PHP_URL_HOST));
        $allowed = collect(config('push.allowed_host_suffixes'))->contains(fn ($suffix) => str_ends_with($host, $suffix));

        if (! $allowed) {
            throw ValidationException::withMessages(['endpoint' => 'Service de notification non reconnu.']);
        }

        PushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            [
                'user_id' => $request->user()->id, // un appareil partagé passe au dernier utilisateur connecté
                'endpoint' => $data['endpoint'],
                'p256dh_key' => $data['keys']['p256dh'],
                'auth_token' => $data['keys']['auth'],
                'content_encoding' => $data['contentEncoding'] ?? 'aes128gcm',
                'user_agent' => substr((string) $request->userAgent(), 0, 250),
            ],
        );

        return response()->json(['data' => ['ok' => true]], 201);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))
            ->delete();

        return response()->json(['data' => ['ok' => true]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $p = NotificationPreference::where('user_id', $request->user()->id)->first();

        return response()->json(['data' => [
            'quiet_start' => $p?->quiet_start ? substr($p->quiet_start, 0, 5) : null,
            'quiet_end' => $p?->quiet_end ? substr($p->quiet_end, 0, 5) : null,
            'muted_types' => $p?->muted_types ?? [],
            'mutable_types' => collect(NotificationType::mutableCases())
                ->map(fn (NotificationType $c) => ['value' => $c->value, 'label' => $c->label()])->all(),
        ]]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'quiet_start' => ['nullable', 'date_format:H:i', 'required_with:quiet_end'],
            'quiet_end' => ['nullable', 'date_format:H:i', 'required_with:quiet_start'],
            'muted_types' => ['nullable', 'array'],
            'muted_types.*' => [Rule::in(array_map(fn (NotificationType $c) => $c->value, NotificationType::mutableCases()))],
        ]);

        NotificationPreference::updateOrCreate(
            ['user_id' => $request->user()->id],
            [
                'quiet_start' => $data['quiet_start'] ?? null,
                'quiet_end' => $data['quiet_end'] ?? null,
                'muted_types' => array_values(array_unique($data['muted_types'] ?? [])),
            ],
        );

        return $this->preferences($request);
    }

    /** Envoie une notification de test à soi-même (vérifie l'abonnement, la file d'attente et le push). */
    public function test(Request $request, NotificationService $notifications): JsonResponse
    {
        $notification = $notifications->notify(
            $request->user(),
            NotificationType::Test,
            'Notification de test',
            'Si vous voyez ceci, les notifications fonctionnent.',
        );

        return response()->json(['data' => ['id' => $notification?->id]], 201);
    }
}