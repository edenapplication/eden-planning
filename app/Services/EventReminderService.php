<?php

namespace App\Services;

use App\Enums\NotificationType as T;
use App\Models\EventParticipant;
use App\Models\Setting;

/** Rappel de début d'événement. Réutilise le délai « rappel avant le début » des paramètres. */
class EventReminderService
{
    public function __construct(private NotificationService $notifications)
    {
    }

    public function run(): int
    {
        $limit = now()->addMinutes((int) Setting::get('start_reminder_minutes', 10));
        $count = 0;

        EventParticipant::where('response', '!=', 'declined')
            ->whereHas('event', fn ($q) => $q->where('status', 'scheduled')->where('starts_at', '>', now())->where('starts_at', '<=', $limit))
            ->with(['event', 'user'])
            ->each(function (EventParticipant $p) use (&$count) {
                $event = $p->event;
                $where = $event->location ? " — {$event->location}" : '';

                $n = $this->notifications->notify(
                    $p->user,
                    T::EventReminder,
                    'Événement bientôt',
                    "« {$event->title} » commence {$this->notifications->when($event->starts_at)}{$where}.",
                    null,
                    ['event_id' => $event->id],
                    "event_reminder:{$event->id}:{$p->user_id}:{$event->starts_at->getTimestamp()}",
                    false,
                    $event,
                );

                $count += $n ? 1 : 0;
            });

        return $count;
    }
}