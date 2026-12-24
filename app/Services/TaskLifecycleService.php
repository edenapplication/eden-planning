<?php

namespace App\Services;

use App\Enums\PauseType;
use App\Enums\PlanningMode;
use App\Enums\RequestStatus;
use App\Enums\TaskStatus;
use App\Events\TaskTransitioned;
use App\Exceptions\BusinessRuleException;
use App\Models\Setting;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskPause;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Cycle de vie d'une tâche. Chaque action : verrou de ligne, contrôle de version,
 * autorisation (policy), vérification de la machine à états, écriture, historique.
 */
class TaskLifecycleService
{
    public function __construct(
        private HierarchyService $hierarchy,
        private PlanningService $planning,
        private TaskHistoryService $history,
    ) {
    }

    public function accept(Task $task, User $actor, ?int $estimatedMinutes = null, ?int $expectedVersion = null): Task
    {
        return $this->transition(
            $task, TaskStatus::Scheduled, 'accepted', $actor, 'accept',
            expectedVersion: $expectedVersion,
            attributes: function (Task $t) use ($estimatedMinutes) {
                if ($t->planning_mode === PlanningMode::FixedSlot && $t->planned_end_at <= now()) {
                    throw BusinessRuleException::make('slot_elapsed', 'Le créneau de cette tâche est déjà passé.');
                }

                return [
                    'accepted_at' => now(),
                    'estimated_minutes_assignee' => $estimatedMinutes ?? $t->estimated_minutes_assignee,
                ];
            },
            after: fn (Task $t) => $this->respondToAssignment($t, RequestStatus::Accepted),
        );
    }

    public function reject(Task $task, User $actor, string $reason, ?int $expectedVersion = null): Task
    {
        $reason = $this->requireReason($reason);

        return $this->transition(
            $task, TaskStatus::Rejected, 'rejected', $actor, 'reject',
            expectedVersion: $expectedVersion,
            reason: $reason,
            after: fn (Task $t) => $this->respondToAssignment($t, RequestStatus::Rejected, $reason),
        );
    }

    /**
     * Le demandeur réattribue une tâche refusée, expirée ou planifiée.
     * $slot : planned_start_at, planned_end_at, duration_minutes ou due_at (optionnels).
     * $options : force, acknowledge_warnings.
     */
    public function reassign(
        Task $task,
        User $actor,
        int $assigneeId,
        array $slot = [],
        array $options = [],
        ?int $expectedVersion = null,
    ): Task {
        return $this->transition(
            $task, TaskStatus::PendingAcceptance, 'reassigned', $actor, 'update',
            expectedVersion: $expectedVersion,
            lockUserId: $assigneeId,
            attributes: function (Task $t) use ($actor, $assigneeId, $slot, $options) {
                $new = User::findOrFail($assigneeId);

                if ($new->id === $actor->id) {
                    throw BusinessRuleException::make(
                        'reassign_to_self',
                        'Pour vous attribuer la tâche, annulez-la et créez une tâche personnelle.',
                    );
                }
                if (! $this->hierarchy->canAssign($actor, $new)) {
                    throw BusinessRuleException::make('assignment_forbidden', 'Attribution impossible à ce collaborateur.', [], 403);
                }

                $attrs = ['assignee_id' => $new->id, 'accepted_at' => null, 'estimated_minutes_assignee' => null];
                $meta = [];
                $now = CarbonImmutable::now('UTC');

                if ($t->planning_mode === PlanningMode::FixedSlot) {
                    $existingMinutes = $this->planning->minutesBetween($t->planned_start_at, $t->planned_end_at);
                    $start = isset($slot['planned_start_at']) ? $this->planning->parse($slot['planned_start_at']) : CarbonImmutable::instance($t->planned_start_at);

                    if (isset($slot['planned_end_at'])) {
                        $end = $this->planning->parse($slot['planned_end_at']);
                    } elseif (isset($slot['planned_start_at'])) {
                        $end = $start->addMinutes((int) ($slot['duration_minutes'] ?? $existingMinutes));
                    } else {
                        $end = CarbonImmutable::instance($t->planned_end_at);
                    }

                    if ($end <= $start) {
                        throw ValidationException::withMessages(['planned_end_at' => 'La fin doit être après le début.']);
                    }
                    if ($start < $now->subMinutes(5)) {
                        throw BusinessRuleException::make('slot_in_past', 'Indiquez un nouveau créneau : l\'ancien est dépassé.');
                    }

                    $result = $this->planning->enforce($actor, $new, $start, $end, $options, $t->id);

                    $attrs += ['planned_start_at' => $start, 'planned_end_at' => $end, 'due_at' => $end];
                    $meta['forced_insertion'] = $result['forced'] ?: null;
                } else {
                    $due = isset($slot['due_at']) ? $this->planning->parse($slot['due_at']) : CarbonImmutable::instance($t->due_at);

                    if ($due <= $now) {
                        throw BusinessRuleException::make('due_in_past', 'Indiquez une nouvelle échéance dans le futur.');
                    }

                    $attrs['due_at'] = $due;
                }

                $attrs['_meta'] = array_filter($meta, fn ($v) => $v !== null);

                return $attrs;
            },
            after: function (Task $t, ?User $actor) {
                // Les affectations précédentes (en attente ou acceptées) sont remplacées
                $t->assignments()
                    ->whereIn('status', [RequestStatus::Pending->value, RequestStatus::Accepted->value])
                    ->update(['status' => RequestStatus::Replaced->value, 'ended_at' => now()]);

                TaskAssignment::create([
                    'task_id' => $t->id,
                    'user_id' => $t->assignee_id,
                    'assigned_by' => $actor->id,
                    'type' => 'reassignment',
                    'status' => RequestStatus::Pending,
                ]);
            },
        );
    }

    public function start(Task $task, User $actor, ?int $expectedVersion = null): Task
    {
        return $this->transition(
            $task, TaskStatus::InProgress, 'started', $actor, 'start',
            expectedVersion: $expectedVersion,
            lockUserId: $task->assignee_id,
            attributes: function (Task $t) {
                $this->assertNoOtherInProgress($t);

                return ['actual_start_at' => $t->actual_start_at ?? now()];
            },
        );
    }

    /** Démarrage automatique par le scheduler (aucun acteur humain). */
    public function autoStart(Task $task): Task
    {
        return $this->transition(
            $task, TaskStatus::InProgress, 'auto_started', null, null,
            lockUserId: $task->assignee_id,
            attributes: function (Task $t) {
                if ($t->planning_mode !== PlanningMode::FixedSlot || $t->planned_start_at > now() || $t->planned_end_at <= now()) {
                    throw BusinessRuleException::make('not_due', 'La tâche n\'est pas à démarrer maintenant.');
                }

                $this->assertNoOtherInProgress($t);

                return ['actual_start_at' => $t->actual_start_at ?? now()];
            },
        );
    }

    public function pause(Task $task, User $actor, string $reason, ?int $expectedVersion = null): Task
    {
        $reason = $this->requireReason($reason);

        return $this->transition(
            $task, TaskStatus::Paused, 'paused', $actor, 'pause',
            expectedVersion: $expectedVersion,
            reason: $reason,
            after: fn (Task $t, ?User $a, TaskStatus $from) => TaskPause::create([
                'task_id' => $t->id,
                'type' => PauseType::Pause,
                'started_by' => $a->id,
                'reason' => $reason,
                'status_before' => $from->value,
                'started_at' => now(),
            ]),
        );
    }

    public function resume(Task $task, User $actor, ?int $expectedVersion = null): Task
    {
        return $this->transition(
            $task, TaskStatus::InProgress, 'resumed', $actor, 'resume',
            expectedVersion: $expectedVersion,
            lockUserId: $task->assignee_id,
            attributes: function (Task $t) {
                $this->assertNoOtherInProgress($t);

                return [];
            },
            after: fn (Task $t, ?User $a) => $this->closeOpenPauses($t, $a),
        );
    }

    public function complete(Task $task, User $actor, ?int $expectedVersion = null): Task
    {
        return $this->transition(
            $task, TaskStatus::Completed, 'completed', $actor, 'complete',
            expectedVersion: $expectedVersion,
            attributes: fn () => ['actual_end_at' => now()],
        );
    }

    public function suspend(Task $task, User $actor, string $reason, ?int $expectedVersion = null): Task
    {
        $reason = $this->requireReason($reason);

        return $this->transition(
            $task, TaskStatus::Suspended, 'suspended', $actor, 'suspend',
            expectedVersion: $expectedVersion,
            reason: $reason,
            after: fn (Task $t, ?User $a, TaskStatus $from) => TaskPause::create([
                'task_id' => $t->id,
                'type' => PauseType::Suspension,
                'started_by' => $a->id,
                'reason' => $reason,
                'status_before' => $from->value,
                'started_at' => now(),
            ]),
        );
    }

    /** Lève la suspension : retour à l'état précédent (planifiée si une autre tâche est entre-temps en cours). */
    public function liftSuspension(Task $task, User $actor, ?int $expectedVersion = null): Task
    {
        return $this->transition(
            $task,
            function (Task $t): TaskStatus {
                $before = $t->pauses()->whereNull('ended_at')->latest('started_at')->value('status_before');

                $hasOther = Task::forAssignee($t->assignee_id)
                    ->where('status', TaskStatus::InProgress->value)
                    ->where('id', '!=', $t->id)
                    ->exists();

                return $before === TaskStatus::InProgress->value && ! $hasOther
                    ? TaskStatus::InProgress
                    : TaskStatus::Scheduled;
            },
            'suspension_lifted', $actor, 'liftSuspension',
            expectedVersion: $expectedVersion,
            lockUserId: $task->assignee_id,
            after: fn (Task $t, ?User $a) => $this->closeOpenPauses($t, $a),
        );
    }

    public function cancel(Task $task, User $actor, string $reason, ?int $expectedVersion = null): Task
    {
        $reason = $this->requireReason($reason);

        return $this->transition(
            $task, TaskStatus::Cancelled, 'cancelled', $actor, 'cancel',
            expectedVersion: $expectedVersion,
            attributes: fn () => ['cancelled_at' => now(), 'cancellation_reason' => $reason],
            reason: $reason,
            after: function (Task $t, ?User $a) {
                $this->closeOpenPauses($t, $a);

                $t->assignments()
                    ->where('status', RequestStatus::Pending->value)
                    ->update(['status' => RequestStatus::Cancelled->value, 'ended_at' => now()]);
            },
        );
    }

    /** Tâche jamais acceptée à l'heure de début (ou à l'échéance) : appelée par le scheduler. */
    public function expire(Task $task): Task
    {
        return $this->transition(
            $task, TaskStatus::Expired, 'expired', null, null,
            attributes: function (Task $t) {
                $overdue = $t->planning_mode === PlanningMode::FixedSlot
                    ? $t->planned_start_at <= now()
                    : $t->due_at <= now();

                if (! $overdue) {
                    throw BusinessRuleException::make('not_overdue', 'La tâche n\'est pas encore expirée.');
                }

                return [];
            },
            after: fn (Task $t) => $t->assignments()
                ->where('status', RequestStatus::Pending->value)
                ->update(['status' => RequestStatus::Cancelled->value, 'ended_at' => now()]),
        );
    }

    public function expireOverdue(): int
    {
        $now = now();
        $count = 0;

        Task::where('status', TaskStatus::PendingAcceptance->value)
            ->where(function ($q) use ($now) {
                $q->where(fn ($q2) => $q2
                    ->where('planning_mode', PlanningMode::FixedSlot->value)
                    ->where('planned_start_at', '<=', $now))
                    ->orWhere(fn ($q2) => $q2
                        ->where('planning_mode', PlanningMode::Deadline->value)
                        ->where('due_at', '<=', $now));
            })
            ->orderBy('id')
            ->chunkById(100, function ($tasks) use (&$count) {
                foreach ($tasks as $task) {
                    try {
                        $this->expire($task);
                        $count++;
                    } catch (BusinessRuleException) {
                        // modifiée entre-temps : ignorée
                    }
                }
            });

        return $count;
    }

    public function autoStartDue(): int
    {
        if (! Setting::get('auto_start_enabled', true)) {
            return 0;
        }

        $now = now();
        $count = 0;

        Task::where('status', TaskStatus::Scheduled->value)
            ->where('planning_mode', PlanningMode::FixedSlot->value)
            ->where('planned_start_at', '<=', $now)
            ->where('planned_end_at', '>', $now)
            ->orderBy('planned_start_at')
            ->chunkById(100, function ($tasks) use (&$count) {
                foreach ($tasks as $task) {
                    try {
                        $this->autoStart($task);
                        $count++;
                    } catch (BusinessRuleException) {
                        // autre tâche en cours ou état modifié : on laisse en « planifiée »
                    }
                }
            });

        return $count;
    }

    /**
     * Noyau commun. $to peut être calculé après verrouillage (closure).
     * $attributes peut contenir une clé '_meta' (données ajoutées à l'historique).
     */
    private function transition(
        Task $task,
        TaskStatus|Closure $to,
        string $action,
        ?User $actor,
        ?string $ability,
        ?int $expectedVersion = null,
        array|Closure $attributes = [],
        ?string $reason = null,
        ?Closure $after = null,
        ?int $lockUserId = null,
    ): Task {
        return DB::transaction(function () use ($task, $to, $action, $actor, $ability, $expectedVersion, $attributes, $reason, $after, $lockUserId) {
            // Ordre de verrouillage constant (utilisateur puis tâche) : pas d'interblocage
            if ($lockUserId !== null) {
                User::whereKey($lockUserId)->lockForUpdate()->first();
            }

            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== null && $t->version !== $expectedVersion) {
                throw BusinessRuleException::make(
                    'stale_version',
                    'La tâche a été modifiée entre-temps. Rechargez la page.',
                    ['current_version' => $t->version],
                    409,
                );
            }

            if ($actor !== null && $ability !== null) {
                Gate::forUser($actor)->authorize($ability, $t);
            }

            $from = $t->status;
            $target = $to instanceof Closure ? $to($t) : $to;

            if (! $from->canTransitionTo($target)) {
                throw BusinessRuleException::make(
                    'invalid_transition',
                    "Action impossible : la tâche est « {$from->label()} ».",
                    ['from' => $from->value, 'to' => $target->value],
                );
            }

            $attrs = $attributes instanceof Closure ? $attributes($t, $target) : $attributes;
            $meta = $attrs['_meta'] ?? [];
            unset($attrs['_meta']);

            $old = ['status' => $from->value];
            foreach (array_keys($attrs) as $key) {
                $old[$key] = $t->getRawOriginal($key);
            }

            $t->forceFill($attrs);
            $t->status = $target;
            $t->version = $t->version + 1;
            $t->save();

            $new = ['status' => $target->value];
            foreach (array_keys($attrs) as $key) {
                $new[$key] = $t->getRawOriginal($key);
            }

            if ($after !== null) {
                $after($t, $actor, $from);
            }

            $this->history->record($t, $actor, $action, $old, $new + $meta, $reason);

            DB::afterCommit(fn () => event(new TaskTransitioned($t, $from, $target, $actor, $action)));

            return $t;
        });
    }

    private function assertNoOtherInProgress(Task $t): void
    {
        $exists = Task::forAssignee($t->assignee_id)
            ->where('status', TaskStatus::InProgress->value)
            ->where('id', '!=', $t->id)
            ->exists();

        if ($exists) {
            throw BusinessRuleException::make(
                'another_task_in_progress',
                'Une autre tâche est déjà en cours. Terminez-la ou mettez-la en pause.',
            );
        }
    }

    private function respondToAssignment(Task $t, RequestStatus $status, ?string $reason = null): void
    {
        $t->assignments()
            ->where('user_id', $t->assignee_id)
            ->where('status', RequestStatus::Pending->value)
            ->latest('id')
            ->first()
            ?->update([
                'status' => $status,
                'rejection_reason' => $reason,
                'responded_at' => now(),
            ]);
    }

    private function closeOpenPauses(Task $t, ?User $actor): void
    {
        $t->pauses()->whereNull('ended_at')->update([
            'ended_at' => now(),
            'ended_by' => $actor?->id,
        ]);
    }

    private function requireReason(?string $reason): string
    {
        $reason = trim((string) $reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Un motif est obligatoire.']);
        }

        return $reason;
    }
}