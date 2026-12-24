<?php

namespace App\Services;

use App\Enums\TaskVisibility;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Règles hiérarchiques centralisées. Niveau 0 = PDG ; plus le nombre est petit, plus on est haut.
 */
class HierarchyService
{
    public function isSuperiorTo(User $a, User $b): bool
    {
        return $a->hierarchy_level < $b->hierarchy_level;
    }

    /** Attribution à soi-même, à un même niveau ou à un niveau inférieur. */
    public function canAssign(User $requester, User $assignee): bool
    {
        return $assignee->isActive()
            && $assignee->hierarchy_level >= $requester->hierarchy_level;
    }

    /** @return Builder<User> */
    public function assignableUsers(User $requester): Builder
    {
        return User::query()
            ->active()
            ->where('hierarchy_level', '>=', $requester->hierarchy_level);
    }

    /**
     * Transfert : la cible ne peut être supérieure ni à l'exécutant courant,
     * ni au demandeur initial.
     */
    public function canTransfer(Task $task, User $target): bool
    {
        $from = $task->assignee;
        $requester = $task->requester;

        return $target->isActive()
            && $target->id !== $from->id
            && $target->hierarchy_level >= $from->hierarchy_level
            && $target->hierarchy_level >= $requester->hierarchy_level;
    }

    /** Soi-même ou un collaborateur de niveau strictement inférieur. */
    public function canViewUser(User $viewer, User $target): bool
    {
        return $viewer->id === $target->id
            || $viewer->hierarchy_level < $target->hierarchy_level;
    }

    /** @return Builder<User> */
    public function visibleUsers(User $viewer): Builder
    {
        return User::query()->where(function (Builder $q) use ($viewer) {
            $q->where('id', $viewer->id)
                ->orWhere('hierarchy_level', '>', $viewer->hierarchy_level);
        });
    }

    /**
     * Périmètre des statistiques : le niveau 0 voit tout, le niveau 1 voit tout
     * sauf le niveau 0, les autres voient leur périmètre de consultation.
     *
     * @return Builder<User>
     */
    public function statsUsers(User $viewer): Builder
    {
        return match (true) {
            $viewer->hierarchy_level === 0 => User::query(),
            $viewer->hierarchy_level === 1 => User::query()->where('hierarchy_level', '>=', 1),
            default => $this->visibleUsers($viewer),
        };
    }

    /**
     * Détail complet d'une tâche. Une tâche confidentielle n'est visible que par
     * le demandeur, l'exécutant et les personnes explicitement partagées.
     */
    public function canViewTaskDetails(User $viewer, Task $task): bool
    {
        if ($viewer->id === $task->requester_id || $viewer->id === $task->assignee_id) {
            return true;
        }

        if ($task->visibility === TaskVisibility::Confidential) {
            return $task->shares()->where('user_id', $viewer->id)->exists();
        }

        return $this->canViewUser($viewer, $task->assignee);
    }

    /** Créneau « Occupé » visible dans un planning, sans le contenu. */
    public function canViewTaskSlot(User $viewer, Task $task): bool
    {
        return $this->canViewTaskDetails($viewer, $task)
            || $this->canViewUser($viewer, $task->assignee);
    }

    /** L'évaluateur est toujours le demandeur initial. */
    public function evaluatorFor(Task $task): User
    {
        return $task->requester;
    }
}