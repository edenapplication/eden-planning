<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\PlanningMode;
use App\Enums\TaskPriority;
use App\Enums\TaskVisibility;
use App\Jobs\SendPushNotification;
use App\Models\Event;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\Task;
use App\Models\User;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Création des notifications. Ne lève jamais d'exception : une notification ratée
 * ne doit pas faire échouer l'action qui l'a déclenchée.
 */
class NotificationService
{
    public function __construct(private PlanningService $planning)
    {
    }

    public function notify(
        User|int|null $recipient,
        NotificationType $type,
        string $title,
        ?string $body = null,
        ?Task $task = null,
        array $data = [],
        ?string $dedupeKey = null,
        bool $sensitive = false,
        ?Event $event = null,
        ?int $pushDelay = null,
    ): ?UserNotification {
        try {
            return $this->deliver($recipient, $type, $title, $body, $task, $data, $dedupeKey, $sensitive, $event, $pushDelay);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function deliver(
        User|int|null $recipient,
        NotificationType $type,
        string $title,
        ?string $body,
        ?Task $task,
        array $data,
        ?string $dedupeKey,
        bool $sensitive,
        ?Event $event,
        ?int $pushDelay,
    ): ?UserNotification {
        $user = $recipient instanceof User ? $recipient : ($recipient ? User::find($recipient) : null);

        if (! $user || ! $user->isActive()) {
            return null;
        }

        if ($dedupeKey !== null && UserNotification::where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }

        // Tâche passée en priorité par un supérieur : l'exécutant doit le voir tout de suite
        if ($task?->is_priority && in_array($type, [NotificationType::TaskAssigned, NotificationType::ReacceptanceRequired], true)) {
            $title = 'Tâche prioritaire à accepter';
            $body = 'Passée en priorité par un supérieur. ' . ($body ?? '');
        }

        $preference = NotificationPreference::where('user_id', $user->id)->first();
        $muted = $type->mutable() && in_array($type->value, (array) ($preference?->muted_types ?? []), true);

        try {
            $notification = UserNotification::create([
                'user_id' => $user->id,
                'type' => $type->value,
                'title' => $title,
                'body' => $body,
                'is_sensitive' => $sensitive
                    || $type->sensitiveByDefault()
                    || ($task?->isConfidential() ?? false)
                    || ($event?->visibility === TaskVisibility::Confidential),
                'task_id' => $task?->id,
                'event_id' => $event?->id,
                'data' => $data ?: null,
                'dedupe_key' => $dedupeKey,
                'read_at' => $muted ? now() : null, // un type désactivé reste dans l'historique, sans compter comme non lu
            ]);
        } catch (UniqueConstraintViolationException) {
            return null; // créée en parallèle par un autre processus
        }

        if ($muted) {
            return $notification;
        }

        $bypassQuiet = $task?->priority === TaskPriority::Urgent || $event?->priority === TaskPriority::Urgent;

        if (! $bypassQuiet && $this->inQuietHours($preference)) {
            return $notification;
        }

        if (filled(config('push.vapid.public_key')) && PushSubscription::where('user_id', $user->id)->exists()) {
            $pending = SendPushNotification::dispatch($notification->id);

            if ($pushDelay) {
                $pending->delay(now()->addSeconds($pushDelay));
            }
        }

        return $notification;
    }

    private function inQuietHours(?NotificationPreference $preference): bool
    {
        if (! $preference || ! $preference->quiet_start || ! $preference->quiet_end) {
            return false;
        }

        $now = CarbonImmutable::now($this->planning->timezone())->format('H:i:s');
        $start = $preference->quiet_start;
        $end = $preference->quiet_end;

        return $start <= $end
            ? ($now >= $start && $now < $end)
            : ($now >= $start || $now < $end); // plage qui passe minuit
    }

    // ---------------------------------------------------------------- Textes

    public function when(?CarbonInterface $date): string
    {
        if (! $date) {
            return '';
        }

        return CarbonImmutable::instance($date)
            ->setTimezone($this->planning->timezone())
            ->locale('fr')
            ->isoFormat('ddd D MMM [à] HH:mm');
    }

    public function taskWhen(Task $task): string
    {
        if ($task->planning_mode === PlanningMode::FixedSlot && $task->planned_start_at) {
            return $this->when($task->planned_start_at);
        }

        return $task->due_at ? 'avant ' . $this->when($task->due_at) : '';
    }

    public function taskLabel(Task $task): string
    {
        return '« ' . Str::limit($task->title, 80) . ' »';
    }
}