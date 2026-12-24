<?php

namespace App\Services;

use App\Enums\PlanningMode;
use App\Enums\RequestStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Events\TaskActivity;
use App\Events\TaskTransitioned;
use App\Exceptions\BusinessRuleException;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Modification d'une tâche par son demandeur.
 * - Champs simples : modifiés, l'exécutant est seulement notifié.
 * - Créneau ou échéance : contrôle de planning ; une tâche planifiée repasse en « en attente d'acceptation ».
 * - Le mode de planification, la visibilité et l'exécutant ne se modifient pas ici
 *   (l'exécutant se change par réattribution).
 */
class TaskUpdateService
{
    private const SOFT = ['title', 'description', 'priority', 'location', 'client_reference', 'category_id'];

    public function __construct(
        private PlanningService $planning,
        private TaskHistoryService $history,
    ) {
    }

    public function update(Task $task, User $actor, array $data, array $options = [], ?int $expectedVersion = null): Task
    {
        $v = Validator::make($data, [
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'priority' => ['sometimes', Rule::enum(TaskPriority::class)],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'client_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:task_categories,id'],
            'planned_start_at' => ['sometimes', 'date'],
            'planned_end_at' => ['sometimes', 'nullable', 'date'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:5', 'max:1440'],
            'due_at' => ['sometimes', 'date'],
        ])->validate();

        return DB::transaction(function () use ($task, $actor, $v, $options, $expectedVersion) {
            // Même ordre de verrouillage que le cycle de vie : utilisateur, puis tâche
            User::whereKey($task->assignee_id)->lockForUpdate()->first();
            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $t->version !== $expectedVersion) {
                throw BusinessRuleException::make(
                    'stale_version',
                    'La tâche a été modifiée entre-temps. Rechargez la page.',
                    ['current_version' => $t->version],
                    409,
                );
            }

            Gate::forUser($actor)->authorize('update', $t);

            $assignee = $t->assignee;
            $status = $t->status;
            $fixed = $t->planning_mode === PlanningMode::FixedSlot;
            $started = in_array($status, [TaskStatus::InProgress, TaskStatus::Paused, TaskStatus::Suspended], true);
            $awaiting = in_array($status, [TaskStatus::PendingAcceptance, TaskStatus::Scheduled], true);

            $touchesSlot = array_intersect(array_keys($v), ['planned_start_at', 'planned_end_at', 'duration_minutes']) !== [];
            $touchesDue = array_key_exists('due_at', $v);

            if ($touchesSlot && ! $fixed) {
                throw BusinessRuleException::make('slot_not_applicable', 'Cette tâche est à échéance : modifiez l\'échéance.');
            }
            if ($touchesDue && $fixed && $awaiting) {
                throw BusinessRuleException::make('due_derived', 'Pour un créneau fixe, modifiez le début, la fin ou la durée.');
            }
            if (($touchesSlot || $touchesDue) && in_array($status, [TaskStatus::Rejected, TaskStatus::Expired], true)) {
                throw BusinessRuleException::make('use_reassign', 'Utilisez la réattribution pour replanifier cette tâche.');
            }
            if ($touchesSlot && $started) {
                throw BusinessRuleException::make('task_started', 'Le créneau d\'une tâche commencée ne se modifie pas. Vous pouvez ajuster son échéance.');
            }

            $old = [];
            $new = [];
            $attrs = [];

            foreach (self::SOFT as $key) {
                if (! array_key_exists($key, $v)) {
                    continue;
                }

                $value = is_string($v[$key]) ? trim($v[$key]) : $v[$key];
                $value = $value === '' ? null : $value;
                $current = $t->{$key};
                $current = $current instanceof \BackedEnum ? $current->value : $current;

                if ($value !== $current) {
                    $attrs[$key] = $value;
                    $old[$key] = $current;
                    $new[$key] = $value;
                }
            }

            $hard = false;
            $deadlineChanged = false;

            if ($touchesSlot) {
                $currentStart = CarbonImmutable::instance($t->planned_start_at);
                $currentEnd = CarbonImmutable::instance($t->planned_end_at);
                $start = isset($v['planned_start_at']) ? $this->planning->parse($v['planned_start_at']) : $currentStart;

                if (! empty($v['planned_end_at'])) {
                    $end = $this->planning->parse($v['planned_end_at']);
                } elseif (! empty($v['duration_minutes'])) {
                    $end = $start->addMinutes((int) $v['duration_minutes']);
                } elseif (isset($v['planned_start_at'])) {
                    $end = $start->addMinutes($this->planning->minutesBetween($currentStart, $currentEnd));
                } else {
                    $end = $currentEnd;
                }

                if ($end <= $start) {
                    throw ValidationException::withMessages(['planned_end_at' => 'La fin doit être après le début.']);
                }

                if (! $start->equalTo($currentStart) || ! $end->equalTo($currentEnd)) {
                    if ($start < CarbonImmutable::now('UTC')->subMinutes(5)) {
                        throw ValidationException::withMessages(['planned_start_at' => 'Le créneau ne peut pas commencer dans le passé.']);
                    }

                    $this->planning->enforce($actor, $assignee, $start, $end, $options, $t->id);

                    $old += [
                        'planned_start_at' => $currentStart->toIso8601String(),
                        'planned_end_at' => $currentEnd->toIso8601String(),
                        'due_at' => $t->due_at->toIso8601String(),
                    ];
                    $new += [
                        'planned_start_at' => $start->toIso8601String(),
                        'planned_end_at' => $end->toIso8601String(),
                        'due_at' => $end->toIso8601String(),
                    ];
                    $attrs += [
                        'planned_start_at' => $start,
                        'planned_end_at' => $end,
                        'due_at' => $end,
                        'estimated_minutes_requester' => $this->planning->minutesBetween($start, $end),
                    ];
                    $hard = true;
                }
            }

            if ($touchesDue) {
                $due = $this->planning->parse($v['due_at']);

                if ($due <= now()) {
                    throw ValidationException::withMessages(['due_at' => 'L\'échéance doit être dans le futur.']);
                }

                if (! $due->equalTo(CarbonImmutable::instance($t->due_at))) {
                    $old['due_at'] = $t->due_at->toIso8601String();
                    $new['due_at'] = $due->toIso8601String();
                    $attrs['due_at'] = $due;

                    // En attente ou planifiée : engagement modifié, donc nouvelle acceptation. Sinon, simple notification.
                    $hard = $hard || $awaiting;
                    $deadlineChanged = true;
                }
            }

            if ($attrs === []) {
                return $t; // rien n'a changé : pas de version, pas d'historique
            }

            $reaccept = $hard && $status === TaskStatus::Scheduled;

            $t->forceFill($attrs);

            if ($reaccept) {
                $t->status = TaskStatus::PendingAcceptance;
                $t->accepted_at = null;
                $t->estimated_minutes_assignee = null;
            }

            $t->version = $t->version + 1;
            $t->save();

            if ($reaccept) {
                $t->assignments()
                    ->whereIn('status', [RequestStatus::Pending->value, RequestStatus::Accepted->value])
                    ->update(['status' => RequestStatus::Replaced->value, 'ended_at' => now()]);

                TaskAssignment::create([
                    'task_id' => $t->id,
                    'user_id' => $t->assignee_id,
                    'assigned_by' => $actor->id,
                    'type' => 'reacceptance',
                    'status' => RequestStatus::Pending,
                ]);
            }

            if ($reaccept) {
                $new['status'] = TaskStatus::PendingAcceptance->value;
                $old['status'] = $status->value;
            }

            $this->history->record($t, $actor, 'updated', $old, $new + array_filter([
                'reacceptance_required' => $reaccept ?: null,
            ]));

            DB::afterCommit(function () use ($t, $actor, $reaccept, $status, $hard, $deadlineChanged) {
                if ($reaccept) {
                    event(new TaskTransitioned($t, $status, TaskStatus::PendingAcceptance, $actor, 'reacceptance_required'));
                }

                event(new TaskActivity($t, 'updated', $actor, [
                    'planning_changed' => $hard || $deadlineChanged,
                    'reacceptance' => $reaccept,
                ]));
            });

            return $t;
        });
    }
}