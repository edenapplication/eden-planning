<?php

namespace App\Support;

use App\Enums\PlanningMode;
use App\Enums\RequestStatus;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskEvaluation;
use App\Models\TaskExtensionRequest;
use App\Models\TaskHistory;
use App\Models\TaskTransferRequest;
use App\Models\User;
use App\Services\HierarchyService;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * Transforme une tâche en tableau JSON selon ce que le demandeur de l'API a le droit de voir :
 * détail complet, fiche de liste, ou simple créneau « Occupé ».
 */
class TaskPresenter
{
    private const HISTORY_LABELS = [
        'created' => 'Tâche créée',
        'accepted' => 'Acceptée',
        'rejected' => 'Refusée',
        'reassigned' => 'Réattribuée',
        'started' => 'Démarrée',
        'auto_started' => 'Démarrée automatiquement',
        'paused' => 'Mise en pause',
        'resumed' => 'Reprise',
        'completed' => 'Terminée',
        'suspended' => 'Suspendue',
        'suspension_lifted' => 'Suspension levée',
        'cancelled' => 'Annulée',
        'expired' => 'Expirée',
        'transfer_requested' => 'Transfert demandé',
        'transfer_approved' => 'Transfert accepté',
        'transfer_rejected' => 'Transfert refusé',
        'transfer_cancelled' => 'Demande de transfert retirée',
        'extension_requested' => 'Prolongation demandée',
        'extension_approved' => 'Prolongation accordée',
        'extension_rejected' => 'Prolongation refusée',
        'extension_cancelled' => 'Demande de prolongation retirée',
        'evaluated' => 'Évaluée',
        'evaluation_edited' => 'Évaluation modifiée',
        'rework_requested' => 'À refaire',
        'shared' => 'Partagée',
        'unshared' => 'Partage retiré',
        'updated' => 'Modifiée',
    ];

    public function __construct(private HierarchyService $hierarchy)
    {
    }

    public function iso(?CarbonInterface $date): ?string
    {
        return $date?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    public function person(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->full_name, 'color' => $user->color] : null;
    }

    /** Fiche complète si le détail est visible ; sinon créneau « Occupé » ; sinon rien. */
    public function forViewer(Task $task, User $viewer): ?array
    {
        if ($this->hierarchy->canViewTaskDetails($viewer, $task)) {
            return $this->summary($task);
        }

        if ($task->planning_mode === PlanningMode::FixedSlot && $this->hierarchy->canViewTaskSlot($viewer, $task)) {
            return $this->slot($task);
        }

        return null;
    }

    /** Ne révèle ni identifiant, ni titre, ni demandeur. */
    public function slot(Task $task): array
    {
        return [
            'id' => null,
            'masked' => true,
            'title' => 'Occupé',
            'status' => ['value' => 'busy', 'label' => 'Occupé'],
            'planning_mode' => PlanningMode::FixedSlot->value,
            'planned_start_at' => $this->iso($task->planned_start_at),
            'planned_end_at' => $this->iso($task->planned_end_at),
            'assignee' => $this->person($task->assignee),
        ];
    }

    public function summary(Task $t): array
    {
        return [
            'id' => $t->id,
            'masked' => false,
            'title' => $t->title,
            'status' => $this->enum($t->status),
            'priority' => $this->enum($t->priority),
            'is_priority' => (bool) $t->is_priority,
            'visibility' => $this->enum($t->visibility),
            'planning_mode' => $t->planning_mode->value,
            'planned_start_at' => $this->iso($t->planned_start_at),
            'planned_end_at' => $this->iso($t->planned_end_at),
            'due_at' => $this->iso($t->due_at),
            'overdue' => ! $t->status->isClosed() && $t->due_at !== null && $t->due_at->isPast(),
            'requester' => $this->person($t->requester),
            'assignee' => $this->person($t->assignee),
            'category' => $t->category?->name,
            'location' => $t->location,
            'is_personal' => $t->isPersonal(),
            'source' => $t->source->value,
            'version' => $t->version,
        ];
    }

    public function detail(Task $t, User $viewer): array
    {
        $t->loadMissing(['requester', 'assignee', 'category', 'shares.user', 'evaluation']);

        $isParty = in_array($viewer->id, [$t->requester_id, $t->assignee_id], true);

        $pendingTransfer = $t->transferRequests()
            ->where('status', RequestStatus::Pending->value)
            ->with(['fromUser', 'toUser'])->latest('id')->first();

        $pendingExtension = $t->extensionRequests()
            ->where('status', RequestStatus::Pending->value)
            ->with('requester')->latest('id')->first();

        $pause = $t->openPause();
        $evaluation = $t->evaluation;

        return $this->summary($t) + [
            'description' => $t->description,
            'client_reference' => $t->client_reference,
            'estimated_minutes_requester' => $t->estimated_minutes_requester,
            'estimated_minutes_assignee' => $t->estimated_minutes_assignee,
            'original_due_at' => $this->iso($t->original_due_at),
            'accepted_at' => $this->iso($t->accepted_at),
            'actual_start_at' => $this->iso($t->actual_start_at),
            'actual_end_at' => $this->iso($t->actual_end_at),
            'cancelled_at' => $this->iso($t->cancelled_at),
            'cancellation_reason' => $t->cancellation_reason,
            'event_id' => $t->event_id,
            'recurrence_rule_id' => $t->recurrence_rule_id,
            'occurrence_date' => $t->occurrence_date?->toDateString(),
            'created_at' => $this->iso($t->created_at),
            'open_pause' => $pause ? [
                'type' => $pause->type->value,
                'reason' => $pause->reason,
                'started_at' => $this->iso($pause->started_at),
            ] : null,
            'pending_transfer' => $pendingTransfer ? [
                'id' => $pendingTransfer->id,
                'from' => $this->person($pendingTransfer->fromUser),
                'to' => $this->person($pendingTransfer->toUser),
                'reason' => $pendingTransfer->reason,
                'created_at' => $this->iso($pendingTransfer->created_at),
            ] : null,
            'pending_extension' => $pendingExtension ? [
                'id' => $pendingExtension->id,
                'requested_by' => $this->person($pendingExtension->requester),
                'reason' => $pendingExtension->reason,
                'previous_due_at' => $this->iso($pendingExtension->previous_due_at),
                'proposed_due_at' => $this->iso($pendingExtension->proposed_due_at),
            ] : null,
            'evaluation' => $isParty && $evaluation ? [
                'rating' => $this->enum($evaluation->rating),
                'comment' => $evaluation->comment,
                'evaluated_at' => $this->iso($evaluation->evaluated_at),
                'edited_at' => $this->iso($evaluation->edited_at),
                'can_edit' => $viewer->id === $evaluation->evaluator_id && $evaluation->canBeEdited(),
            ] : null,
            'shared_with' => $isParty ? $t->shares->map(fn ($s) => $this->person($s->user))->all() : null,
            'abilities' => $this->abilities($t, $viewer, $pendingTransfer, $pendingExtension, $evaluation),
        ];
    }

    public function historyEntry(TaskHistory $h, User $viewer, Task $task): array
    {
        // L'évaluation n'est visible que par le demandeur et l'exécutant
        $private = in_array($h->action, ['evaluated', 'evaluation_edited'], true)
            && ! in_array($viewer->id, [$task->requester_id, $task->assignee_id], true);

        return [
            'id' => $h->id,
            'action' => $h->action,
            'label' => self::HISTORY_LABELS[$h->action] ?? $h->action,
            'actor' => $this->person($h->actor), // null = système
            'reason' => $private ? null : $h->reason,
            'old' => $private ? null : $h->old_values,
            'new' => $private ? null : $h->new_values,
            'created_at' => $this->iso($h->created_at),
        ];
    }

    private function abilities(
        Task $t,
        User $viewer,
        ?TaskTransferRequest $pendingTransfer,
        ?TaskExtensionRequest $pendingExtension,
        ?TaskEvaluation $evaluation,
    ): array {
        $gate = Gate::forUser($viewer);
        $can = fn (string $ability) => $gate->allows($ability, $t);

        $abilities = [
            'update' => $can('update'),
            'cancel' => $can('cancel'),
            'accept' => $can('accept'),
            'reject' => $can('reject'),
            'start' => $can('start'),
            'pause' => $can('pause'),
            'resume' => $can('resume'),
            'complete' => $can('complete'),
            'suspend' => $can('suspend'),
            'lift_suspension' => $can('liftSuspension'),
            'share' => $can('share'),
            'comment' => $can('comment'),
        ];

        $abilities['reassign'] = $abilities['update'] && in_array(
            $t->status,
            [TaskStatus::Rejected, TaskStatus::Scheduled, TaskStatus::Paused, TaskStatus::Expired],
            true,
        );
        $abilities['request_transfer'] = $can('requestTransfer') && $pendingTransfer === null;
        $abilities['request_extension'] = $can('requestExtension') && $pendingExtension === null;
        $abilities['decide_transfer'] = $pendingTransfer !== null && $abilities['update'];
        $abilities['decide_extension'] = $pendingExtension !== null && $can('decideExtension');
        $abilities['cancel_transfer'] = $pendingTransfer !== null && $pendingTransfer->from_user_id === $viewer->id;
        $abilities['cancel_extension'] = $pendingExtension !== null && $pendingExtension->requested_by === $viewer->id;
        $abilities['evaluate'] = $can('evaluate') && $evaluation === null;
        $abilities['edit_evaluation'] = $can('evaluate') && $evaluation !== null && $evaluation->canBeEdited();
        $abilities['rework'] = $can('requestRework') && $evaluation === null;

        return $abilities;
    }

    private function enum(BackedEnum $e): array
    {
        return ['value' => $e->value, 'label' => method_exists($e, 'label') ? $e->label() : (string) $e->value];
    }
}