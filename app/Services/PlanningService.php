<?php

namespace App\Services;

use App\Enums\EventStatus;
use App\Enums\PlanningMode;
use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use App\Models\Holiday;
use App\Models\ScheduleException;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Tout ce qui touche au temps : horaires, jours fériés, absences, chevauchements, charge.
 * Les dates sont stockées en UTC ; les horaires de travail sont en heure locale (Africa/Douala).
 */
class PlanningService
{
    public function __construct(private HierarchyService $hierarchy)
    {
    }

    public function timezone(): string
    {
        return config('app.display_timezone', 'Africa/Douala');
    }

    /** Une chaîne sans fuseau est interprétée en heure locale ; le résultat est toujours en UTC. */
    public function parse(mixed $value): CarbonImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        return CarbonImmutable::parse((string) $value, $this->timezone())->utc();
    }

    public function toLocal(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->setTimezone($this->timezone());
    }

    public function minutesBetween(CarbonInterface $start, CarbonInterface $end): int
    {
        return intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
    }

    public function isHoliday(CarbonInterface $date): bool
    {
        $local = $this->toLocal($date);

        return Holiday::whereDate('date', $local->toDateString())->exists()
            || Holiday::where('is_recurring', true)
                ->whereMonth('date', $local->month)
                ->whereDay('date', $local->day)
                ->exists();
    }

    /** Jour travaillé selon l'horaire et les jours fériés (congés ignorés). */
    public function isWorkingDay(User $user, CarbonInterface $date): bool
    {
        return $this->workingPeriods($user, $date, false) !== [];
    }

    /**
     * Plages de travail d'un jour (en UTC), pause déjà retirée.
     *
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    public function workingPeriods(User $user, CarbonInterface $date, bool $withExceptions = true): array
    {
        $local = $this->toLocal($date)->startOfDay();

        if ($this->isHoliday($local)) {
            return [];
        }

        $day = $user->workSchedule?->days->firstWhere('weekday', $local->dayOfWeekIso);

        if (! $day || ! $day->is_working || ! $day->start_time || ! $day->end_time) {
            return [];
        }

        $at = fn (string $time): CarbonImmutable => $local->setTimeFromTimeString($time)->utc();
        $start = $at($day->start_time);
        $end = $at($day->end_time);
        $periods = [];

        if ($day->break_start && $day->break_end) {
            $breakStart = $at($day->break_start);
            $breakEnd = $at($day->break_end);

            if ($breakStart > $start) {
                $periods[] = [$start, $breakStart < $end ? $breakStart : $end];
            }
            if ($breakEnd < $end) {
                $periods[] = [$breakEnd > $start ? $breakEnd : $start, $end];
            }
        } else {
            $periods[] = [$start, $end];
        }

        if ($withExceptions) {
            $dayStart = $local->utc();
            $dayEnd = $local->addDay()->utc();

            $exceptions = ScheduleException::where('user_id', $user->id)
                ->where('starts_at', '<', $dayEnd)
                ->where('ends_at', '>', $dayStart)
                ->get();

            foreach ($exceptions as $exception) {
                $periods = $this->subtract(
                    $periods,
                    CarbonImmutable::instance($exception->starts_at),
                    CarbonImmutable::instance($exception->ends_at),
                );
            }
        }

        return $periods;
    }

    public function availableMinutes(User $user, CarbonInterface $date): int
    {
        return (int) collect($this->workingPeriods($user, $date))
            ->sum(fn (array $p) => $this->minutesBetween($p[0], $p[1]));
    }

    /** Minutes déjà planifiées sur la journée locale de $date (créneaux fixes et tâches à échéance). */
    public function plannedMinutes(User $user, CarbonInterface $date, ?int $ignoreTaskId = null): int
    {
        $local = $this->toLocal($date)->startOfDay();
        $dayStart = $local->utc();
        $dayEnd = $local->addDay()->utc();

        $tasks = Task::forAssignee($user)->occupyingPlanning()
            ->when($ignoreTaskId, fn ($q) => $q->where('id', '!=', $ignoreTaskId))
            ->where(function ($q) use ($dayStart, $dayEnd) {
                $q->where(fn ($q2) => $q2
                    ->where('planning_mode', PlanningMode::FixedSlot->value)
                    ->where('planned_start_at', '<', $dayEnd)
                    ->where('planned_end_at', '>', $dayStart))
                    ->orWhere(fn ($q2) => $q2
                        ->where('planning_mode', PlanningMode::Deadline->value)
                        ->where('due_at', '>=', $dayStart)
                        ->where('due_at', '<', $dayEnd));
            })->get();

        $minutes = 0;

        foreach ($tasks as $task) {
            if ($task->planning_mode === PlanningMode::FixedSlot) {
                $from = max($task->planned_start_at->getTimestamp(), $dayStart->getTimestamp());
                $to = min($task->planned_end_at->getTimestamp(), $dayEnd->getTimestamp());
                $minutes += max(0, intdiv($to - $from, 60));
            } else {
                $minutes += (int) ($task->estimated_minutes_assignee ?? $task->estimated_minutes_requester ?? 0);
            }
        }

        return $minutes;
    }

    /** Analyse un créneau pour un exécutant : conflits, absences, avertissements. */
    public function check(User $assignee, CarbonInterface $start, CarbonInterface $end, ?int $ignoreTaskId = null): PlanningCheck
    {
        // Les bornes doivent être en UTC pour les requêtes SQL
        $start = CarbonImmutable::instance($start)->utc();
        $end = CarbonImmutable::instance($end)->utc();

        $check = new PlanningCheck();

        $check->taskConflicts = Task::forAssignee($assignee)->occupyingPlanning()
            ->where('planning_mode', PlanningMode::FixedSlot->value)
            ->where('planned_start_at', '<', $end)
            ->where('planned_end_at', '>', $start)
            ->when($ignoreTaskId, fn ($q) => $q->where('id', '!=', $ignoreTaskId))
            ->get(['id', 'planned_start_at', 'planned_end_at', 'visibility'])
            ->map(fn (Task $t) => [
                'id' => $t->id,
                'starts_at' => $t->planned_start_at->toIso8601String(),
                'ends_at' => $t->planned_end_at->toIso8601String(),
                'confidential' => $t->isConfidential(),
            ])->all();

        $check->eventConflicts = Event::where('status', EventStatus::Scheduled->value)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->whereHas('participants', fn ($q) => $q
                ->where('user_id', $assignee->id)
                ->where('response', '!=', 'declined'))
            ->get(['id', 'starts_at', 'ends_at'])
            ->map(fn (Event $e) => [
                'id' => $e->id,
                'starts_at' => $e->starts_at->toIso8601String(),
                'ends_at' => $e->ends_at->toIso8601String(),
            ])->all();

        $check->absences = ScheduleException::where('user_id', $assignee->id)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->get()
            ->map(fn (ScheduleException $e) => [
                'id' => $e->id,
                'type' => $e->type->value,
                'label' => $e->type->label(),
                'starts_at' => $e->starts_at->toIso8601String(),
                'ends_at' => $e->ends_at->toIso8601String(),
            ])->all();

        $warnings = [];
        $holiday = $this->isHoliday($start);

        if ($holiday) {
            $warnings[] = ['code' => 'holiday', 'message' => 'Le créneau tombe un jour férié.'];
        }

        if ($assignee->work_schedule_id) {
            $periods = $this->workingPeriods($assignee, $start, false);

            if (! $holiday) {
                if ($periods === []) {
                    $warnings[] = ['code' => 'non_working_day', 'message' => 'Le créneau tombe un jour non travaillé.'];
                } elseif (! $this->fitsWithin($periods, $start, $end)) {
                    $warnings[] = [
                        'code' => 'outside_hours',
                        'message' => 'Le créneau déborde des horaires de travail ou chevauche la pause.',
                    ];
                }
            }

            $available = $this->availableMinutes($assignee, $start);

            if ($available > 0) {
                $slot = $this->minutesBetween($start, $end);
                $planned = $this->plannedMinutes($assignee, $start, $ignoreTaskId);
                $threshold = (float) Setting::get('workload_threshold', 1.0);

                if ($planned + $slot > $available * $threshold) {
                    $warnings[] = [
                        'code' => 'overload',
                        'message' => 'La charge de la journée dépasse le temps disponible.',
                        'planned_minutes' => $planned + $slot,
                        'available_minutes' => $available,
                    ];
                }
            }
        }

        $check->warnings = $warnings;

        return $check;
    }

    /**
     * Applique les règles d'un créneau fixe. Retourne ['forced' => bool, 'check' => array].
     *
     * Options : force (insertion forcée, supérieur uniquement), acknowledge_warnings.
     */
    public function enforce(
        User $requester,
        User $assignee,
        CarbonInterface $start,
        CarbonInterface $end,
        array $options = [],
        ?int $ignoreTaskId = null,
    ): array {
        $check = $this->check($assignee, $start, $end, $ignoreTaskId);

        if ($check->absences !== []) {
            throw BusinessRuleException::make(
                'assignee_unavailable',
                'Le collaborateur est en congé ou absent sur ce créneau.',
                $check->toArray(),
            );
        }

        $forced = false;

        if ($check->hasConflicts()) {
            if (empty($options['force'])) {
                throw BusinessRuleException::make(
                    'planning_conflict',
                    'Ce créneau chevauche une autre tâche ou un événement.',
                    $check->toArray(),
                );
            }

            if (! $this->hierarchy->isSuperiorTo($requester, $assignee)) {
                throw BusinessRuleException::make(
                    'forced_insertion_forbidden',
                    'Seul un supérieur hiérarchique peut forcer une insertion.',
                    $check->toArray(),
                    403,
                );
            }

            $forced = true;
        }

        if ($check->warnings !== [] && empty($options['acknowledge_warnings'])) {
            throw BusinessRuleException::make(
                'planning_warnings',
                'Ce créneau appelle une confirmation.',
                $check->toArray(),
            );
        }

        return ['forced' => $forced, 'check' => $check->toArray()];
    }

    /** @param array<int, array{0: CarbonImmutable, 1: CarbonImmutable}> $periods */
    private function fitsWithin(array $periods, CarbonInterface $start, CarbonInterface $end): bool
    {
        foreach ($periods as [$from, $to]) {
            if ($from <= $start && $end <= $to) {
                return true;
            }
        }

        return false;
    }

    private function subtract(array $periods, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $result = [];

        foreach ($periods as [$s, $e]) {
            if ($to <= $s || $from >= $e) {
                $result[] = [$s, $e];
                continue;
            }
            if ($from > $s) {
                $result[] = [$s, $from];
            }
            if ($to < $e) {
                $result[] = [$to, $e];
            }
        }

        return $result;
    }
}