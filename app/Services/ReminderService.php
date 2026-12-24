<?php

namespace App\Services;

use App\Enums\NotificationType as T;
use App\Enums\TaskStatus;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskAssignment;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Rappels déclenchés par le planificateur (une fois par minute).
 * Chaque rappel a une clé unique : le planificateur peut repasser ou redémarrer sans doublon.
 */
class ReminderService
{
    public function __construct(
        private NotificationService $notifications,
        private PlanningService $planning,
    ) {
    }

    /** @return array<string, int> */
    public function run(): array
    {
        $result = [];

        foreach (['start_soon', 'acceptance_urgent', 'ending_soon', 'overdue', 'acceptance', 'evaluation'] as $name) {
            try {
                $result[$name] = $this->{$this->method($name)}();
            } catch (Throwable $e) {
                report($e); // un rappel en erreur ne bloque pas les autres
                $result[$name] = -1;
            }
        }

        return $result;
    }

    private function method(string $name): string
    {
        return match ($name) {
            'start_soon' => 'startSoon',
            'acceptance_urgent' => 'acceptanceUrgent',
            'ending_soon' => 'endingSoon',
            'overdue' => 'overdue',
            'acceptance' => 'acceptance',
            'evaluation' => 'evaluation',
        };
    }

    /** Tâche planifiée qui démarre dans les prochaines minutes. */
    private function startSoon(): int
    {
        $limit = now()->addMinutes((int) Setting::get('start_reminder_minutes', 10));
        $count = 0;

        Task::where('status', TaskStatus::Scheduled->value)
            ->where('planning_mode', 'fixed_slot')
            ->where('planned_start_at', '>', now())
            ->where('planned_start_at', '<=', $limit)
            ->with(['assignee', 'requester'])
            ->each(function (Task $t) use (&$count) {
                $n = $this->notifications->notify(
                    $t->assignee,
                    T::TaskStartSoon,
                    'Votre tâche démarre bientôt',
                    $this->notifications->taskLabel($t) . ' — ' . $this->notifications->taskWhen($t) . '.',
                    $t,
                    [],
                    'start_soon:' . $t->id . ':' . $t->planned_start_at->getTimestamp(),
                );
                $count += $n ? 1 : 0;
            });

        return $count;
    }

    /** Tâche pas encore acceptée alors que son créneau approche. */
    private function acceptanceUrgent(): int
    {
        $limit = now()->addMinutes((int) Setting::get('acceptance_urgent_minutes', 60));
        $count = 0;

        Task::where('status', TaskStatus::PendingAcceptance->value)
            ->where('planning_mode', 'fixed_slot')
            ->where('planned_start_at', '>', now())
            ->where('planned_start_at', '<=', $limit)
            ->with(['assignee', 'requester'])
            ->each(function (Task $t) use (&$count) {
                $n = $this->notifications->notify(
                    $t->assignee,
                    T::AcceptanceUrgent,
                    'Acceptation urgente',
                    $this->notifications->taskLabel($t) . ' démarre ' . $this->notifications->taskWhen($t) . ' et attend votre réponse.',
                    $t,
                    [],
                    'acceptance_urgent:' . $t->id . ':' . $t->planned_start_at->getTimestamp(),
                );
                $count += $n ? 1 : 0;
            });

        return $count;
    }

    /** Tâche en cours qui arrive à son échéance. */
    private function endingSoon(): int
    {
        $limit = now()->addMinutes((int) Setting::get('end_reminder_minutes', 10));
        $count = 0;

        Task::where('status', TaskStatus::InProgress->value)
            ->where('due_at', '>', now())
            ->where('due_at', '<=', $limit)
            ->with(['assignee'])
            ->each(function (Task $t) use (&$count) {
                $n = $this->notifications->notify(
                    $t->assignee,
                    T::TaskEndingSoon,
                    'Votre tâche se termine bientôt',
                    $this->notifications->taskLabel($t) . ' — échéance ' . $this->notifications->when($t->due_at) . '.',
                    $t,
                    [],
                    'ending_soon:' . $t->id . ':' . $t->due_at->getTimestamp(), // une prolongation relance le rappel
                );
                $count += $n ? 1 : 0;
            });

        return $count;
    }

    /** Échéance dépassée (dans les dernières 24 h) : exécutant et demandeur sont prévenus une fois. */
    private function overdue(): int
    {
        $count = 0;

        Task::whereIn('status', [TaskStatus::Scheduled->value, TaskStatus::InProgress->value, TaskStatus::Paused->value])
            ->where('due_at', '<=', now())
            ->where('due_at', '>=', now()->subDay())
            ->with(['assignee', 'requester'])
            ->each(function (Task $t) use (&$count) {
                $stamp = $t->due_at->getTimestamp();
                $label = $this->notifications->taskLabel($t);

                $n = $this->notifications->notify($t->assignee, T::TaskOverdue, 'Tâche en retard',
                    "L'échéance de {$label} est dépassée.", $t, [], "overdue:{$t->id}:{$stamp}:assignee");
                $count += $n ? 1 : 0;

                if (! $t->isPersonal()) {
                    $n = $this->notifications->notify($t->requester, T::TaskOverdue, 'Tâche en retard',
                        "{$label} confiée à {$t->assignee->full_name} est en retard.", $t, [], "overdue:{$t->id}:{$stamp}:requester");
                    $count += $n ? 1 : 0;
                }
            });

        return $count;
    }

    /** Première relance si l'exécutant n'a pas répondu après le délai prévu. */
    private function acceptance(): int
    {
        $hours = (int) Setting::get('acceptance_reminder_hours', 24);
        $count = 0;

        TaskAssignment::where('status', 'pending')
            ->where('created_at', '<=', now()->subHours($hours))
            ->with(['task.requester', 'task.assignee'])
            ->each(function (TaskAssignment $a) use (&$count) {
                $t = $a->task;

                if (! $t || $t->status !== TaskStatus::PendingAcceptance || $t->assignee_id !== $a->user_id) {
                    return;
                }

                $n = $this->notifications->notify(
                    $t->assignee,
                    T::AcceptanceReminder,
                    'Une tâche attend votre réponse',
                    $this->notifications->taskLabel($t) . ' de ' . $t->requester->full_name . ' attend votre réponse.',
                    $t,
                    [],
                    'acceptance_reminder:' . $a->id,
                );
                $count += $n ? 1 : 0;
            });

        return $count;
    }

    /**
     * Relances d'évaluation au demandeur : à 24 h, 48 h, puis tous les 3 jours, 5 au maximum,
     * dans la plage horaire autorisée. Seul le rappel le plus récent est envoyé.
     */
    private function evaluation(): int
    {
        [$from, $to] = array_pad((array) Setting::get('evaluation_reminder_window', ['08:00', '18:00']), 2, null);
        $local = CarbonImmutable::now($this->planning->timezone())->format('H:i');

        if ($local < ($from ?: '08:00') || $local >= ($to ?: '18:00')) {
            return 0;
        }

        $now = CarbonImmutable::now('UTC');
        $count = 0;

        Task::where('status', TaskStatus::Completed->value)
            ->whereColumn('requester_id', '!=', 'assignee_id')
            ->whereNotNull('actual_end_at')
            ->where('actual_end_at', '>=', now()->subDays(30))
            ->whereDoesntHave('evaluation')
            ->with(['requester', 'assignee'])
            ->each(function (Task $t) use ($now, &$count) {
                if (! $t->requester->isActive()) {
                    return; // pas de rappel pour un compte désactivé
                }

                $times = $this->evaluationTimes($t);
                $index = null;

                foreach ($times as $i => $time) {
                    if ($time <= $now) {
                        $index = $i;
                    }
                }

                if ($index === null) {
                    return;
                }

                $hours = intdiv($now->getTimestamp() - $t->actual_end_at->getTimestamp(), 3600);
                $ago = $hours < 48 ? "{$hours} h" : intdiv($hours, 24) . ' jours';

                $n = $this->notifications->notify(
                    $t->requester,
                    T::EvaluationReminder,
                    'Tâche à évaluer',
                    $this->notifications->taskLabel($t) . " est terminée depuis {$ago}. Merci de l'évaluer.",
                    $t,
                    [],
                    'evaluation_reminder:' . $t->id . ':' . $t->actual_end_at->getTimestamp() . ':' . $index,
                );
                $count += $n ? 1 : 0;
            });

        return $count;
    }

    /** @return array<int, CarbonImmutable> */
    private function evaluationTimes(Task $t): array
    {
        $offsets = collect((array) Setting::get('evaluation_reminder_hours', [24, 48]))
            ->map(fn ($h) => (int) $h)
            ->filter(fn ($h) => $h > 0)
            ->sort()->values()->all() ?: [24];

        $repeat = max(1, (int) Setting::get('evaluation_reminder_repeat_days', 3));
        $max = max(1, (int) Setting::get('evaluation_reminder_max', 5));

        $end = CarbonImmutable::instance($t->actual_end_at);
        $times = array_map(fn (int $h) => $end->addHours($h), $offsets);

        while (count($times) < $max) {
            $times[] = end($times)->addDays($repeat);
        }

        return array_slice($times, 0, $max);
    }
}