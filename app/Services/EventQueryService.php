<?php

namespace App\Services;

use App\Enums\EventResponse;
use App\Models\Event;
use App\Models\User;
use App\Support\EventPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class EventQueryService
{
    public function __construct(
        private HierarchyService $hierarchy,
        private EventPresenter $presenter,
    ) {
    }

    /** Événements où l'utilisateur est organisateur ou participant. Scopes : upcoming, invitations, past. */
    public function mine(User $viewer, array $f): LengthAwarePaginator
    {
        $query = Event::query()
            ->with(['organizer', 'participants.user'])
            ->whereHas('participants', fn ($q) => $q->where('user_id', $viewer->id));

        $scope = $f['scope'] ?? 'upcoming';

        switch ($scope) {
            case 'invitations':
                $query->where('status', 'scheduled')
                    ->where('starts_at', '>', now())
                    ->whereHas('participants', fn ($q) => $q->where('user_id', $viewer->id)->where('response', EventResponse::Pending->value));
                break;

            case 'past':
                $query->where(fn ($q) => $q->where('status', 'cancelled')->orWhere('ends_at', '<', now()));
                break;

            default:
                $query->where('status', 'scheduled')->where('ends_at', '>=', now());
        }

        $query->orderBy('starts_at', $scope === 'past' ? 'desc' : 'asc')->orderBy('id');

        return $query->paginate(min(50, max(1, (int) ($f['per_page'] ?? 20))));
    }

    /**
     * Événements de la période pour l'agenda de collaborateurs visibles.
     * Les événements confidentiels dont on n'est pas participant sont réduits à un créneau « Occupé ».
     *
     * @param  array<int, int>  $userIds
     */
    public function agenda(User $viewer, CarbonImmutable $from, CarbonImmutable $to, array $userIds): array
    {
        $visible = $this->hierarchy->visibleUsers($viewer)->active()->pluck('id')->all();
        $ids = array_values(array_intersect($userIds !== [] ? $userIds : [$viewer->id], $visible));

        if ($ids === []) {
            return [];
        }

        $events = Event::query()
            ->with(['organizer', 'participants.user'])
            ->where('status', 'scheduled')
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->whereHas('participants', fn ($q) => $q->whereIn('user_id', $ids)->where('response', '!=', EventResponse::Declined->value))
            ->orderBy('starts_at')
            ->limit(500)
            ->get();

        return $events->map(function (Event $e) use ($viewer, $ids) {
            $inView = $e->participants
                ->filter(fn ($p) => in_array($p->user_id, $ids, true) && $p->response !== EventResponse::Declined)
                ->pluck('user_id')->values()->all();

            $item = $this->presenter->canViewDetails($e, $viewer)
                ? $this->presenter->summary($e, $viewer)
                : $this->presenter->slot($e);

            return $item + ['user_ids' => $inView];
        })->all();
    }
}