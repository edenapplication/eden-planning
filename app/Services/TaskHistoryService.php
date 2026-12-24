<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskHistory;
use App\Models\User;

class TaskHistoryService
{
    public function record(
        Task $task,
        ?User $actor,
        string $action,
        array $old = [],
        array $new = [],
        ?string $reason = null,
    ): TaskHistory {
        return TaskHistory::create([
            'task_id' => $task->id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'reason' => $reason,
        ]);
    }
}