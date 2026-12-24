<?php

namespace App\Listeners;

use App\Enums\NotificationType as T;
use App\Events\TaskActivity;
use App\Events\TaskCreated;
use App\Events\TaskTransitioned;
use App\Models\Task;
use App\Models\TaskExtensionRequest;
use App\Models\TaskHistory;
use App\Models\TaskTransferRequest;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Events\Dispatcher;
use Throwable;

/**
 * Transforme les événements métier en notifications.
 * Les méthodes ne commencent pas par « handle » pour éviter tout double enregistrement
 * par la découverte automatique des écouteurs de Laravel.
 */
class TaskNotificationSubscriber
{
    public function __construct(private NotificationService $notifications)
    {
    }

    public function subscribe(Dispatcher $events): array
    {
        return [
            TaskCreated::class => 'onCreated',
            TaskTransitioned::class => 'onTransitioned',
            TaskActivity::class => 'onActivity',
        ];
    }

    public function onCreated(TaskCreated $event): void
    {
        $this->safely(function () use ($event) {
            $t = $event->task->loadMissing(['requester', 'assignee']);

            if (! $t->isPersonal()) {
                $this->notifications->notify(
                    $t->assignee,
                    T::TaskAssigned,
                    'Nouvelle tâche à accepter',
                    "{$t->requester->full_name} vous confie {$this->label($t)} — {$this->notifications->taskWhen($t)}.",
                    $t,
                    [],
                    'assigned:' . $t->id . ':v' . $t->version,
                );
            }

            foreach ($t->shares()->pluck('user_id') as $userId) {
                $this->notifications->notify(
                    $userId,
                    T::TaskShared,
                    'Tâche partagée avec vous',
                    "{$t->requester->full_name} a partagé {$this->label($t)} avec vous.",
                    $t,
                );
            }
        });
    }

    public function onTransitioned(TaskTransitioned $event): void
    {
        $this->safely(function () use ($event) {
            $t = $event->task->loadMissing(['requester', 'assignee']);
            $actor = $event->actor;
            $personal = $t->isPersonal();
            $label = $this->label($t);

            // Une tâche personnelle ne notifie personne d'autre, sauf l'alarme de démarrage
            if ($personal && $event->action !== 'auto_started') {
                return;
            }

            switch ($event->action) {
                case 'accepted':
                    $this->to($t->requester, $actor, T::TaskAccepted, 'Tâche acceptée', "{$t->assignee->full_name} a accepté {$label}.", $t);
                    break;

                case 'rejected':
                    $this->to($t->requester, $actor, T::TaskRejected, 'Tâche refusée',
                        $this->withReason("{$t->assignee->full_name} a refusé {$label}. Réattribuez-la ou annulez-la.", $this->lastReason($t, 'rejected')), $t);
                    break;

                case 'reassigned':
                    $this->to($t->assignee, $actor, T::TaskAssigned, 'Nouvelle tâche à accepter',
                        "{$t->requester->full_name} vous confie {$label} — {$this->notifications->taskWhen($t)}.", $t, [],
                        'assigned:' . $t->id . ':v' . $t->version);
                    break;

                case 'reacceptance_required':
                    $this->to($t->assignee, $actor, T::ReacceptanceRequired, 'Nouvelle acceptation requise',
                        "Le planning de {$label} a changé ({$this->notifications->taskWhen($t)}). Merci de confirmer.", $t, [],
                        'reaccept:' . $t->id . ':v' . $t->version);
                    break;

                case 'started':
                    $this->to($t->requester, $actor, T::TaskStarted, 'Tâche démarrée', "{$t->assignee->full_name} a démarré {$label}.", $t);
                    break;

                case 'auto_started':
                    $this->to($t->assignee, null, T::TaskAutoStarted, 'Votre tâche démarre maintenant', "{$label} vient de démarrer.", $t, [],
                        'auto_started:' . $t->id . ':v' . $t->version);

                    if (! $personal) {
                        $this->to($t->requester, null, T::TaskStarted, 'Tâche démarrée', "{$label} a démarré automatiquement.", $t);
                    }
                    break;

                case 'paused':
                    $this->to($t->requester, $actor, T::TaskPaused, 'Tâche en pause',
                        $this->withReason("{$t->assignee->full_name} a mis {$label} en pause.", $this->lastReason($t, 'paused')), $t);
                    break;

                case 'resumed':
                    $this->to($t->requester, $actor, T::TaskResumed, 'Tâche reprise', "{$t->assignee->full_name} a repris {$label}.", $t);
                    break;

                case 'completed':
                    $this->to($t->requester, $actor, T::TaskCompleted, 'Tâche terminée', "{$label} est terminée. Pensez à l'évaluer.", $t);
                    break;

                case 'suspended':
                    $this->to($t->assignee, $actor, T::TaskSuspended, 'Tâche suspendue',
                        $this->withReason("{$label} a été suspendue par {$t->requester->full_name}.", $this->lastReason($t, 'suspended')), $t);
                    break;

                case 'suspension_lifted':
                    $this->to($t->assignee, $actor, T::SuspensionLifted, 'Suspension levée', "La suspension de {$label} est levée.", $t);
                    break;

                case 'cancelled':
                    $this->to($t->assignee, $actor, T::TaskCancelled, 'Tâche annulée',
                        $this->withReason("{$t->requester->full_name} a annulé {$label}.", $t->cancellation_reason), $t);
                    break;

                case 'expired':
                    $this->to($t->assignee, null, T::TaskExpired, 'Tâche expirée', "{$label} n'a pas été acceptée à temps.", $t);
                    $this->to($t->requester, null, T::TaskExpired, 'Tâche expirée',
                        "{$label} n'a pas été acceptée par {$t->assignee->full_name}. Réattribuez-la ou annulez-la.", $t);
                    break;

                case 'rework_requested':
                    $this->to($t->assignee, $actor, T::TaskRework, 'Tâche à refaire',
                        $this->withReason("{$t->requester->full_name} demande de refaire {$label}.", $this->lastReason($t, 'rework_requested')), $t);
                    break;
            }
        });
    }

    public function onActivity(TaskActivity $event): void
    {
        $this->safely(function () use ($event) {
            $t = $event->task->loadMissing(['requester', 'assignee']);
            $actor = $event->actor;
            $label = $this->label($t);
            $data = $event->data;

            switch ($event->action) {
                case 'transfer_requested':
                    $name = $actor?->full_name ?? $t->assignee->full_name;
                    $this->to($t->requester, $actor, T::TransferRequested, 'Demande de transfert',
                        "{$name} demande à transférer {$label}.", $t, ['request_id' => $data['request_id'] ?? null]);
                    break;

                case 'transfer_approved':
                case 'transfer_rejected':
                    $request = TaskTransferRequest::find($data['request_id'] ?? 0);

                    if ($request) {
                        $approved = $event->action === 'transfer_approved';
                        $this->to($request->from_user_id, $actor,
                            $approved ? T::TransferApproved : T::TransferRejected,
                            $approved ? 'Transfert accepté' : 'Transfert refusé',
                            $approved ? "Votre demande de transfert de {$label} est acceptée." : "Votre demande de transfert de {$label} est refusée.",
                            $t);
                    }
                    break;

                case 'transfer_cancelled':
                    $this->to($t->requester, $actor, T::TransferCancelled, 'Demande de transfert retirée', "La demande de transfert de {$label} a été retirée.", $t);
                    break;

                case 'extension_requested':
                    $name = $actor?->full_name ?? $t->assignee->full_name;
                    $this->to($t->requester, $actor, T::ExtensionRequested, 'Demande de prolongation',
                        "{$name} demande une prolongation pour {$label}.", $t, ['request_id' => $data['request_id'] ?? null]);
                    break;

                case 'extension_approved':
                case 'extension_rejected':
                    $request = TaskExtensionRequest::find($data['request_id'] ?? 0);

                    if ($request) {
                        $approved = $event->action === 'extension_approved';
                        $this->to($request->requested_by, $actor,
                            $approved ? T::ExtensionApproved : T::ExtensionRejected,
                            $approved ? 'Prolongation accordée' : 'Prolongation refusée',
                            $approved ? "Nouvelle échéance de {$label} : {$this->notifications->when($t->due_at)}." : "Votre demande de prolongation de {$label} est refusée.",
                            $t);
                    }
                    break;

                case 'extension_cancelled':
                    $this->to($t->requester, $actor, T::ExtensionCancelled, 'Demande de prolongation retirée', "La demande de prolongation de {$label} a été retirée.", $t);
                    break;

                case 'evaluated':
                case 'evaluation_edited':
                    $this->to($t->assignee, $actor, T::TaskEvaluated, 'Tâche évaluée', "{$label} a été évaluée. Consultez le détail.", $t, [], null, true);
                    break;

                case 'commented':
                    $ids = collect([$t->requester_id, $t->assignee_id])->merge($t->shares()->pluck('user_id'))->unique();
                    $name = $actor?->full_name ?? 'Un collaborateur';

                    foreach ($ids as $userId) {
                        $this->to($userId, $actor, T::TaskCommented, 'Nouveau commentaire', "{$name} a commenté {$label}.", $t, ['comment_id' => $data['comment_id'] ?? null]);
                    }
                    break;

                case 'shared':
                    foreach ((array) ($data['user_ids'] ?? []) as $userId) {
                        $this->to($userId, $actor, T::TaskShared, 'Tâche partagée avec vous', "{$t->requester->full_name} a partagé {$label} avec vous.", $t);
                    }
                    break;

                case 'updated':
                    // Si une nouvelle acceptation est requise, la transition a déjà notifié
                    if (empty($data['reacceptance'])) {
                        $body = ! empty($data['planning_changed'])
                            ? "{$t->requester->full_name} a modifié le planning de {$label} ({$this->notifications->taskWhen($t)})."
                            : "{$t->requester->full_name} a modifié {$label}.";

                        $this->to($t->assignee, $actor, T::TaskUpdated, 'Tâche modifiée', $body, $t);
                    }
                    break;
            }
        });
    }

    // ---------------------------------------------------------------- Utilitaires

    private function to(
        User|int $recipient,
        ?User $actor,
        T $type,
        string $title,
        ?string $body,
        Task $task,
        array $data = [],
        ?string $dedupeKey = null,
        bool $sensitive = false,
    ): void {
        $recipientId = $recipient instanceof User ? $recipient->id : $recipient;

        if ($actor && $actor->id === $recipientId) {
            return; // on ne notifie jamais quelqu'un de sa propre action
        }

        $this->notifications->notify($recipient, $type, $title, $body, $task, array_filter($data, fn ($v) => $v !== null), $dedupeKey, $sensitive);
    }

    private function label(Task $task): string
    {
        return $this->notifications->taskLabel($task);
    }

    private function lastReason(Task $task, string $action): ?string
    {
        return TaskHistory::where('task_id', $task->id)->where('action', $action)->latest('id')->value('reason');
    }

    private function withReason(string $body, ?string $reason): string
    {
        return $reason ? "{$body} Motif : {$reason}" : $body;
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}