<?php

namespace App\Policies;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Services\HierarchyService;

class TaskPolicy
{
    public function __construct(private HierarchyService $hierarchy)
    {
    }

    public function viewAny(User $user): bool
    {
        return $user->isActive();
    }

    /** Détail complet (contenu masqué côté serveur si confidentiel). */
    public function view(User $user, Task $task): bool
    {
        return $this->hierarchy->canViewTaskDetails($user, $task);
    }

    /** Créneau « Occupé » dans un planning. */
    public function viewSlot(User $user, Task $task): bool
    {
        return $this->hierarchy->canViewTaskSlot($user, $task);
    }

    public function create(User $user): bool
    {
        return $user->isActive();
    }

    public function update(User $user, Task $task): bool
    {
        return $this->isRequester($user, $task) && ! $task->status->isClosed();
    }

    public function cancel(User $user, Task $task): bool
    {
        return $this->isRequester($user, $task) && ! $task->status->isClosed();
    }

    public function accept(User $user, Task $task): bool
    {
        return $this->isAssignee($user, $task) && $task->status === TaskStatus::PendingAcceptance;
    }

    public function reject(User $user, Task $task): bool
    {
        return $this->accept($user, $task);
    }

    public function start(User $user, Task $task): bool
    {
        return $this->isAssignee($user, $task) && $task->status === TaskStatus::Scheduled;
    }

    public function pause(User $user, Task $task): bool
    {
        return $this->isAssignee($user, $task) && $task->status === TaskStatus::InProgress;
    }

    public function resume(User $user, Task $task): bool
    {
        return $this->isAssignee($user, $task) && $task->status === TaskStatus::Paused;
    }

    public function complete(User $user, Task $task): bool
    {
        return $this->isAssignee($user, $task) && $task->status === TaskStatus::InProgress;
    }

    public function suspend(User $user, Task $task): bool
    {
        return $this->isRequester($user, $task)
            && ! $task->isPersonal()
            && in_array($task->status, [TaskStatus::Scheduled, TaskStatus::InProgress], true);
    }

    public function liftSuspension(User $user, Task $task): bool
    {
        return $this->isRequester($user, $task) && $task->status === TaskStatus::Suspended;
    }

    public function requestTransfer(User $user, Task $task): bool
    {
        return $this->isAssignee($user, $task)
            && ! $task->isPersonal()
            && in_array($task->status, [TaskStatus::Scheduled, TaskStatus::Paused], true);
    }

    public function requestExtension(User $user, Task $task): bool
    {
        return $this->isAssignee($user, $task)
            && ! $task->isPersonal()
            && in_array($task->status, [TaskStatus::Scheduled, TaskStatus::InProgress, TaskStatus::Paused], true);
    }

    public function decideExtension(User $user, Task $task): bool
    {
        return $this->isRequester($user, $task) && ! $task->isPersonal();
    }

    /** Pas d'évaluation sur une tâche personnelle. */
    public function evaluate(User $user, Task $task): bool
    {
        return $this->isRequester($user, $task)
            && ! $task->isPersonal()
            && $task->status === TaskStatus::Completed;
    }

    public function requestRework(User $user, Task $task): bool
    {
        return $this->evaluate($user, $task);
    }

    public function comment(User $user, Task $task): bool
    {
        return $user->isActive()
            && $task->status !== TaskStatus::Cancelled
            && $this->hierarchy->canViewTaskDetails($user, $task);
    }

    public function share(User $user, Task $task): bool
    {
        return $this->isRequester($user, $task) && $task->isConfidential();
    }

    private function isRequester(User $user, Task $task): bool
    {
        return $user->isActive() && $user->id === $task->requester_id;
    }

    private function isAssignee(User $user, Task $task): bool
    {
        return $user->isActive() && $user->id === $task->assignee_id;
    }
}