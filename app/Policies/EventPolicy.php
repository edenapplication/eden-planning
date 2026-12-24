<?php

namespace App\Policies;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\User;

class EventPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive();
    }

    public function view(User $user, Event $event): bool
    {
        return $user->id === $event->organizer_id
            || $event->participants()->where('user_id', $user->id)->exists();
    }

    /** Le PDG et les personnes à qui cette permission est déléguée. */
    public function create(User $user): bool
    {
        return $user->isActive() && $user->hasPermission('events.create');
    }

    public function update(User $user, Event $event): bool
    {
        return $user->isActive()
            && $user->id === $event->organizer_id
            && $event->status === EventStatus::Scheduled;
    }

    public function cancel(User $user, Event $event): bool
    {
        return $this->update($user, $event);
    }

    public function respond(User $user, Event $event): bool
    {
        return $user->isActive()
            && $event->status === EventStatus::Scheduled
            && $event->participants()->where('user_id', $user->id)->exists();
    }
}