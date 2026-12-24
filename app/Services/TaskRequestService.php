<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Events\TaskActivity;
use App\Exceptions\BusinessRuleException;
use App\Models\Task;
use App\Models\TaskExtensionRequest;
use App\Models\TaskTransferRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Demandes de transfert et de prolongation.
 * Ordre de verrouillage constant : demande, puis utilisateur, puis tâche.
 */
class TaskRequestService
{
    public function __construct(
        private HierarchyService $hierarchy,
        private TaskLifecycleService $lifecycle,
        private TaskHistoryService $history,
        private PlanningService $planning,
    ) {
    }

    // ---------------------------------------------------------------- Transferts

    public function requestTransfer(Task $task, User $actor, int $targetId, string $reason): TaskTransferRequest
    {
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($task, $actor, $targetId, $reason) {
            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('requestTransfer', $t);

            if ($t->transferRequests()->where('status', RequestStatus::Pending->value)->exists()) {
                throw BusinessRuleException::make('request_pending', 'Une demande de transfert est déjà en attente.', [], 409);
            }

            $target = User::findOrFail($targetId);

            if ($target->id === $t->requester_id) {
                throw BusinessRuleException::make(
                    'transfer_to_requester',
                    'Le demandeur ne peut pas être la cible d\'un transfert. Proposez-lui plutôt d\'annuler ou de réattribuer.',
                );
            }

            if (! $this->hierarchy->canTransfer($t, $target)) {
                throw BusinessRuleException::make(
                    'transfer_forbidden',
                    'Ce collaborateur ne peut pas recevoir cette tâche (niveau hiérarchique ou compte inactif).',
                    [],
                    403,
                );
            }

            $request = TaskTransferRequest::create([
                'task_id' => $t->id,
                'from_user_id' => $actor->id,
                'to_user_id' => $target->id,
                'reason' => $reason,
                'status' => RequestStatus::Pending,
            ]);

            $this->history->record($t, $actor, 'transfer_requested', [], ['to_user_id' => $target->id, 'request_id' => $request->id], $reason);
            $this->emit($t, 'transfer_requested', $actor, ['request_id' => $request->id]);

            return $request;
        });
    }

    /**
     * Décision du demandeur. En cas d'acceptation, $slot ($options) peuvent être nécessaires
     * (tâche déjà commencée : nouveau créneau ou nouvelle échéance).
     */
    public function decideTransfer(
        TaskTransferRequest $request,
        User $actor,
        bool $approve,
        ?string $reason = null,
        array $slot = [],
        array $options = [],
        ?int $expectedVersion = null,
    ): TaskTransferRequest {
        if (! $approve) {
            $reason = $this->requireReason($reason);
        }

        return DB::transaction(function () use ($request, $actor, $approve, $reason, $slot, $options, $expectedVersion) {
            $r = TaskTransferRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->assertPending($r);

            $task = Task::findOrFail($r->task_id);

            Gate::forUser($actor)->authorize('update', $task);

            if ($task->isPersonal() || $r->from_user_id !== $task->assignee_id) {
                throw BusinessRuleException::make('stale_request', 'Cette demande ne correspond plus à la situation de la tâche.', [], 409);
            }

            if ($approve) {
                // Le cycle de vie verrouille l'utilisateur puis la tâche, contrôle la hiérarchie et le planning
                $this->lifecycle->reassign($task, $actor, $r->to_user_id, $slot, $options, $expectedVersion);

                $task->pauses()->whereNull('ended_at')->update(['ended_at' => now(), 'ended_by' => $actor->id]);

                TaskTransferRequest::where('task_id', $task->id)
                    ->where('id', '!=', $r->id)
                    ->where('status', RequestStatus::Pending->value)
                    ->update(['status' => RequestStatus::Replaced->value, 'responded_at' => now()]);

                TaskExtensionRequest::where('task_id', $task->id)
                    ->where('status', RequestStatus::Pending->value)
                    ->update(['status' => RequestStatus::Replaced->value, 'decided_at' => now()]);

                $r->update(['status' => RequestStatus::Accepted, 'responded_at' => now(), 'response_reason' => $reason]);
                $this->history->record($task, $actor, 'transfer_approved', [], ['request_id' => $r->id, 'to_user_id' => $r->to_user_id], $reason);
                $this->emit($task, 'transfer_approved', $actor, ['request_id' => $r->id]);
            } else {
                $this->assertVersion($task, $expectedVersion);

                $r->update(['status' => RequestStatus::Rejected, 'responded_at' => now(), 'response_reason' => $reason]);
                $this->history->record($task, $actor, 'transfer_rejected', [], ['request_id' => $r->id], $reason);
                $this->emit($task, 'transfer_rejected', $actor, ['request_id' => $r->id]);
            }

            return $r->fresh();
        });
    }

    /** L'exécutant retire sa propre demande. */
    public function cancelTransfer(TaskTransferRequest $request, User $actor): TaskTransferRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $r = TaskTransferRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($r->from_user_id !== $actor->id) {
                throw BusinessRuleException::make('forbidden', 'Seul l\'auteur peut retirer cette demande.', [], 403);
            }

            $this->assertPending($r);

            $r->update(['status' => RequestStatus::Cancelled, 'responded_at' => now()]);

            $task = Task::findOrFail($r->task_id);
            $this->history->record($task, $actor, 'transfer_cancelled', [], ['request_id' => $r->id]);
            $this->emit($task, 'transfer_cancelled', $actor, ['request_id' => $r->id]);

            return $r->fresh();
        });
    }

    // -------------------------------------------------------------- Prolongations

    public function requestExtension(Task $task, User $actor, string $proposedDueAt, string $reason): TaskExtensionRequest
    {
        $reason = $this->requireReason($reason);
        $proposed = $this->planning->parse($proposedDueAt);

        return DB::transaction(function () use ($task, $actor, $proposed, $reason) {
            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('requestExtension', $t);

            if ($t->extensionRequests()->where('status', RequestStatus::Pending->value)->exists()) {
                throw BusinessRuleException::make('request_pending', 'Une demande de prolongation est déjà en attente.', [], 409);
            }

            if ($proposed <= now() || $proposed <= $t->due_at) {
                throw ValidationException::withMessages([
                    'proposed_due_at' => 'La nouvelle échéance doit être dans le futur et postérieure à l\'échéance actuelle.',
                ]);
            }

            $request = TaskExtensionRequest::create([
                'task_id' => $t->id,
                'requested_by' => $actor->id,
                'reason' => $reason,
                'previous_due_at' => $t->due_at,
                'proposed_due_at' => $proposed,
                'status' => RequestStatus::Pending,
            ]);

            $this->history->record($t, $actor, 'extension_requested', [], [
                'request_id' => $request->id,
                'previous_due_at' => $t->due_at->toIso8601String(),
                'proposed_due_at' => $proposed->toIso8601String(),
            ], $reason);
            $this->emit($t, 'extension_requested', $actor, ['request_id' => $request->id]);

            return $request;
        });
    }

    public function decideExtension(
        TaskExtensionRequest $request,
        User $actor,
        bool $approve,
        ?string $reason = null,
        ?int $expectedVersion = null,
    ): TaskExtensionRequest {
        if (! $approve) {
            $reason = $this->requireReason($reason);
        }

        return DB::transaction(function () use ($request, $actor, $approve, $reason, $expectedVersion) {
            $r = TaskExtensionRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->assertPending($r);

            $t = Task::whereKey($r->task_id)->lockForUpdate()->firstOrFail();
            $this->assertVersion($t, $expectedVersion);

            Gate::forUser($actor)->authorize('decideExtension', $t);

            if ($t->status->isClosed()) {
                throw BusinessRuleException::make('task_closed', 'La tâche est déjà clôturée.', [], 409);
            }

            if ($approve) {
                if ($r->proposed_due_at <= now() || $r->proposed_due_at <= $t->due_at) {
                    throw BusinessRuleException::make(
                        'extension_obsolete',
                        'La date proposée n\'est plus pertinente : demandez une nouvelle prolongation.',
                        [],
                        409,
                    );
                }

                $old = ['due_at' => $t->due_at->toIso8601String()];

                $t->forceFill(['due_at' => $r->proposed_due_at, 'version' => $t->version + 1])->save();

                $this->history->record($t, $actor, 'extension_approved', $old, [
                    'due_at' => $r->proposed_due_at->toIso8601String(),
                    'request_id' => $r->id,
                ], $reason);
            } else {
                $this->history->record($t, $actor, 'extension_rejected', [], ['request_id' => $r->id], $reason);
            }

            $r->update([
                'status' => $approve ? RequestStatus::Accepted : RequestStatus::Rejected,
                'decided_by' => $actor->id,
                'decision_reason' => $reason,
                'decided_at' => now(),
            ]);

            $this->emit($t, $approve ? 'extension_approved' : 'extension_rejected', $actor, ['request_id' => $r->id]);

            return $r->fresh();
        });
    }

    public function cancelExtension(TaskExtensionRequest $request, User $actor): TaskExtensionRequest
    {
        return DB::transaction(function () use ($request, $actor) {
            $r = TaskExtensionRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($r->requested_by !== $actor->id) {
                throw BusinessRuleException::make('forbidden', 'Seul l\'auteur peut retirer cette demande.', [], 403);
            }

            $this->assertPending($r);

            $r->update(['status' => RequestStatus::Cancelled, 'decided_at' => now()]);

            $task = Task::findOrFail($r->task_id);
            $this->history->record($task, $actor, 'extension_cancelled', [], ['request_id' => $r->id]);
            $this->emit($task, 'extension_cancelled', $actor, ['request_id' => $r->id]);

            return $r->fresh();
        });
    }

    // ---------------------------------------------------------------- Utilitaires

    private function assertPending(TaskTransferRequest|TaskExtensionRequest $request): void
    {
        if ($request->status !== RequestStatus::Pending) {
            throw BusinessRuleException::make('request_closed', 'Cette demande a déjà été traitée.', [], 409);
        }
    }

    private function assertVersion(Task $task, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && $task->version !== $expectedVersion) {
            throw BusinessRuleException::make(
                'stale_version',
                'La tâche a été modifiée entre-temps. Rechargez la page.',
                ['current_version' => $task->version],
                409,
            );
        }
    }

    private function emit(Task $task, string $action, User $actor, array $data = []): void
    {
        DB::afterCommit(fn () => event(new TaskActivity($task, $action, $actor, $data)));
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