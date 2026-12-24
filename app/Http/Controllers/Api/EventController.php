<?php

namespace App\Http\Controllers\Api;

use App\Models\Event;
use App\Services\EventQueryService;
use App\Services\EventService;
use App\Support\EventPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class EventController extends ApiController
{
    private const FIELDS = ['title', 'description', 'location', 'starts_at', 'ends_at', 'priority', 'visibility', 'participant_ids'];

    public function __construct(
        private EventService $events,
        private EventQueryService $queries,
        private EventPresenter $eventPresenter,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'scope' => ['nullable', 'in:upcoming,invitations,past'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $user = $request->user();
        $page = $this->queries->mine($user, $v);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Event $e) => $this->eventPresenter->summary($e, $user))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->eventFor($request, $id);

        return $this->eventResponse($id, $request);
    }

    public function store(Request $request): JsonResponse
    {
        $event = $this->events->create(
            $request->user(),
            Arr::only((array) $request->input(), self::FIELDS),
            $request->boolean('acknowledge_conflicts'),
        );

        return $this->eventResponse($event->id, $request, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $event = $this->eventFor($request, $id);

        $this->events->update(
            $request->user(),
            $event,
            Arr::only((array) $request->input(), self::FIELDS),
            $request->boolean('acknowledge_conflicts'),
        );

        return $this->eventResponse($id, $request);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        $this->events->cancel($request->user(), $this->eventFor($request, $id), $data['reason']);

        return $this->eventResponse($id, $request);
    }

    public function respond(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'accept' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->events->respond($request->user(), $this->eventFor($request, $id), $request->boolean('accept'), $data['reason'] ?? null);

        return $this->eventResponse($id, $request);
    }

    /** 404 (et non 403) si l'événement n'est pas visible : son existence n'est pas révélée. */
    private function eventFor(Request $request, int $id): Event
    {
        $event = Event::with(['organizer', 'participants.user'])->findOrFail($id);

        if (! $this->eventPresenter->canViewDetails($event, $request->user())) {
            abort(404);
        }

        return $event;
    }

    private function eventResponse(int $id, Request $request, int $status = 200): JsonResponse
    {
        $event = Event::with(['organizer', 'participants.user'])->findOrFail($id);

        return response()->json(['data' => $this->eventPresenter->detail($event, $request->user())], $status);
    }
}