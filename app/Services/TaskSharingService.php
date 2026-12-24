<?php

namespace App\Services;

use App\Events\TaskActivity;
use App\Models\Task;
use App\Models\TaskShare;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Personnes autorisées à voir une tâche confidentielle. Seul le demandeur gère la liste.
 */
class TaskSharingService
{
    public function __construct(private TaskHistoryService $history)
    {
    }

    /** @param array<int, int|string> $userIds  @return array<int, int> identifiants réellement ajoutés */
    public function share(Task $task, User $actor, array $userIds): array
    {
        return DB::transaction(function () use ($task, $actor, $userIds) {
            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('share', $t);

            $valid = User::active()
                ->whereIn('id', collect($userIds)->map(fn ($id) => (int) $id)->unique()->all())
                ->whereNotIn('id', [$t->requester_id, $t->assignee_id])
                ->pluck('id');

            $added = [];

            foreach ($valid as $userId) {
                $share = TaskShare::firstOrCreate(
                    ['task_id' => $t->id, 'user_id' => $userId],
                    ['granted_by' => $actor->id],
                );

                if ($share->wasRecentlyCreated) {
                    $added[] = $userId;
                }
            }

            if ($added !== []) {
                $this->history->record($t, $actor, 'shared', [], ['user_ids' => $added]);
                DB::afterCommit(fn () => event(new TaskActivity($t, 'shared', $actor, ['user_ids' => $added])));
            }

            return $added;
        });
    }

    public function unshare(Task $task, User $actor, int $userId): bool
    {
        return DB::transaction(function () use ($task, $actor, $userId) {
            $t = Task::whereKey($task->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('share', $t);

            $deleted = TaskShare::where('task_id', $t->id)->where('user_id', $userId)->delete() > 0;

            if ($deleted) {
                $this->history->record($t, $actor, 'unshared', ['user_id' => $userId]);
                DB::afterCommit(fn () => event(new TaskActivity($t, 'unshared', $actor, ['user_id' => $userId])));
            }

            return $deleted;
        });
    }
}