<?php

namespace App\Services;

use App\Enums\Appreciation;
use App\Enums\TaskStatus;
use App\Events\TaskActivity;
use App\Events\TaskTransitioned;
use App\Exceptions\BusinessRuleException;
use App\Models\Task;
use App\Models\TaskEvaluation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Évaluation par le demandeur initial, et « à refaire ».
 */
class TaskReviewService
{
    public function __construct(
        private TaskHistoryService $history,
        private PlanningService $planning,
    ) {
    }

    public function evaluate(Task $task, User $actor, string $rating, ?string $comment = null): TaskEvaluation
    {
        $data = $this->validated($rating, $comment);

        return DB::transaction(function () use ($task, $actor, $data) {
            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('evaluate', $t);

            if ($t->evaluation()->exists()) {
                throw BusinessRuleException::make('already_evaluated', 'Cette tâche est déjà évaluée.', [], 409);
            }

            $evaluation = TaskEvaluation::create([
                'task_id' => $t->id,
                'evaluator_id' => $actor->id, // toujours le demandeur initial
                'rating' => Appreciation::from($data['rating']),
                'comment' => $data['comment'],
                'evaluated_at' => now(),
            ]);

            $this->history->record($t, $actor, 'evaluated', [], ['rating' => $data['rating']], $data['comment']);
            DB::afterCommit(fn () => event(new TaskActivity($t, 'evaluated', $actor, ['evaluation_id' => $evaluation->id])));

            return $evaluation;
        });
    }

    /** Modifiable pendant la durée réglée (paramètre evaluation_edit_hours, 24 h par défaut). */
    public function editEvaluation(Task $task, User $actor, string $rating, ?string $comment = null): TaskEvaluation
    {
        $data = $this->validated($rating, $comment);

        return DB::transaction(function () use ($task, $actor, $data) {
            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('evaluate', $t);

            $evaluation = $t->evaluation()->lockForUpdate()->first();

            if (! $evaluation) {
                throw BusinessRuleException::make('not_evaluated', 'Cette tâche n\'a pas encore été évaluée.', [], 404);
            }

            if (! $evaluation->canBeEdited()) {
                throw BusinessRuleException::make('evaluation_locked', 'Le délai de modification de l\'évaluation est dépassé.', [], 403);
            }

            $old = ['rating' => $evaluation->rating->value, 'comment' => $evaluation->comment];

            $evaluation->update([
                'rating' => Appreciation::from($data['rating']),
                'comment' => $data['comment'],
                'edited_at' => now(),
            ]);

            $this->history->record($t, $actor, 'evaluation_edited', $old, ['rating' => $data['rating'], 'comment' => $data['comment']]);
            DB::afterCommit(fn () => event(new TaskActivity($t, 'evaluation_edited', $actor, ['evaluation_id' => $evaluation->id])));

            return $evaluation->fresh();
        });
    }

    /**
     * « À refaire » : seulement avant évaluation. La tâche repart en cours,
     * ou planifiée si l'exécutant a déjà une autre tâche en cours.
     */
    public function requestRework(
        Task $task,
        User $actor,
        string $reason,
        ?string $newDueAt = null,
        ?int $expectedVersion = null,
    ): Task {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Un motif est obligatoire.']);
        }

        $due = $newDueAt ? $this->planning->parse($newDueAt) : null;

        if ($due && $due <= now()) {
            throw ValidationException::withMessages(['new_due_at' => 'La nouvelle échéance doit être dans le futur.']);
        }

        return DB::transaction(function () use ($task, $actor, $reason, $due, $expectedVersion) {
            // Même ordre que le cycle de vie : utilisateur, puis tâche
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

            Gate::forUser($actor)->authorize('requestRework', $t);

            if ($t->evaluation()->exists()) {
                throw BusinessRuleException::make('already_evaluated', 'La tâche est déjà évaluée : le « à refaire » n\'est plus possible.', [], 409);
            }

            $busy = Task::forAssignee($t->assignee_id)
                ->where('status', TaskStatus::InProgress->value)
                ->where('id', '!=', $t->id)
                ->exists();

            $from = $t->status;
            $target = $busy ? TaskStatus::Scheduled : TaskStatus::InProgress;

            if (! $from->canTransitionTo($target)) {
                throw BusinessRuleException::make('invalid_transition', 'Action impossible dans l\'état actuel.');
            }

            $old = [
                'status' => $from->value,
                'actual_end_at' => $t->actual_end_at?->toIso8601String(),
                'due_at' => $t->due_at->toIso8601String(),
            ];

            $t->forceFill([
                'status' => $target,
                'actual_end_at' => null,
                'due_at' => $due ?? $t->due_at,
                'version' => $t->version + 1,
            ])->save();

            $this->history->record($t, $actor, 'rework_requested', $old, [
                'status' => $target->value,
                'due_at' => $t->due_at->toIso8601String(),
            ], $reason);

            DB::afterCommit(function () use ($t, $from, $target, $actor) {
                event(new TaskTransitioned($t, $from, $target, $actor, 'rework_requested'));
                event(new TaskActivity($t, 'rework_requested', $actor));
            });

            return $t;
        });
    }

    private function validated(string $rating, ?string $comment): array
    {
        $data = Validator::make(
            ['rating' => $rating, 'comment' => $comment],
            [
                'rating' => ['required', Rule::enum(Appreciation::class)],
                'comment' => ['nullable', 'string', 'max:2000'],
            ],
        )->validate();

        $comment = isset($data['comment']) ? trim($data['comment']) : null;
        $data['comment'] = $comment === '' ? null : $comment;

        return $data;
    }
}