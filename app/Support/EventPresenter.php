<?php

namespace App\Support;

use App\Enums\EventStatus;
use App\Enums\TaskVisibility;
use App\Models\Event;
use App\Models\User;
use BackedEnum;

/** Transforme un événement en JSON selon ce que le demandeur de l'API a le droit de voir. */
class EventPresenter
{
    public function __construct(private TaskPresenter $base)
    {
    }

    /** Organisateur, participants ; sinon, pour un événement normal, les supérieurs d'un participant. */
    public function canViewDetails(Event $e, User $viewer): bool
    {
        $e->loadMissing('participants.user');

        if ($viewer->id === $e->organizer_id || $e->participants->contains(fn ($p) => $p->user_id === $viewer->id)) {
            return true;
        }

        if ($e->visibility === TaskVisibility::Confidential) {
            return false;
        }

        return $e->participants->contains(fn ($p) => $p->user && $viewer->hierarchy_level < $p->user->hierarchy_level);
    }

    /** Ne révèle ni identifiant, ni titre, ni lieu, ni organisateur. */
    public function slot(Event $e): array
    {
        return [
            'kind' => 'event',
            'id' => null,
            'masked' => true,
            'title' => 'Occupé',
            'starts_at' => $this->base->iso($e->starts_at),
            'ends_at' => $this->base->iso($e->ends_at),
            'status' => ['value' => 'busy', 'label' => 'Occupé'],
        ];
    }

    public function summary(Event $e, User $viewer): array
    {
        $e->loadMissing(['organizer', 'participants']);
        $mine = $e->participants->firstWhere('user_id', $viewer->id);

        return [
            'kind' => 'event',
            'id' => $e->id,
            'masked' => false,
            'title' => $e->title,
            'starts_at' => $this->base->iso($e->starts_at),
            'ends_at' => $this->base->iso($e->ends_at),
            'location' => $e->location,
            'status' => $this->enum($e->status),
            'priority' => $this->enum($e->priority),
            'visibility' => $this->enum($e->visibility),
            'organizer' => $this->base->person($e->organizer),
            'is_organizer' => $viewer->id === $e->organizer_id,
            'my_response' => $mine ? $this->enum($mine->response) : null,
            'participants_count' => $e->participants->count(),
        ];
    }

    public function detail(Event $e, User $viewer): array
    {
        $e->loadMissing(['organizer', 'participants.user']);

        $organizer = $viewer->id === $e->organizer_id;
        $mine = $e->participants->firstWhere('user_id', $viewer->id);
        $scheduled = $e->status === EventStatus::Scheduled;

        $participants = $e->participants
            ->sortBy(fn ($p) => ($p->user_id === $e->organizer_id ? '0' : '1') . mb_strtolower((string) $p->user?->last_name))
            ->values()
            ->map(fn ($p) => [
                'user' => $this->base->person($p->user),
                'is_organizer' => $p->user_id === $e->organizer_id,
                'response' => $this->enum($p->response),
                'decline_reason' => ($organizer || $p->user_id === $viewer->id) ? $p->decline_reason : null,
                'responded_at' => $this->base->iso($p->responded_at),
            ])->all();

        return $this->summary($e, $viewer) + [
            'description' => $e->description,
            'cancelled_at' => $this->base->iso($e->cancelled_at),
            'cancellation_reason' => $e->cancellation_reason,
            'participants' => $participants,
            'counts' => [
                'accepted' => $e->participants->filter(fn ($p) => $p->response->value === 'accepted')->count(),
                'declined' => $e->participants->filter(fn ($p) => $p->response->value === 'declined')->count(),
                'pending' => $e->participants->filter(fn ($p) => $p->response->value === 'pending')->count(),
            ],
            'abilities' => [
                'update' => $organizer && $scheduled && $e->ends_at->isFuture(),
                'cancel' => $organizer && $scheduled && $e->ends_at->isFuture(),
                'respond' => $mine !== null && ! $organizer && $scheduled && $e->starts_at->isFuture(),
            ],
        ];
    }

    private function enum(BackedEnum $e): array
    {
        return ['value' => $e->value, 'label' => method_exists($e, 'label') ? $e->label() : (string) $e->value];
    }
}