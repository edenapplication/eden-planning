<?php

namespace App\Services;

use App\Events\TaskActivity;
use App\Exceptions\BusinessRuleException;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Fil de discussion d'une tâche. Visible et alimenté uniquement par ceux qui voient le détail de la tâche.
 */
class TaskCommentService
{
    public function __construct(private HierarchyService $hierarchy)
    {
    }

    public function add(Task $task, User $actor, string $body): TaskComment
    {
        Gate::forUser($actor)->authorize('comment', $task);

        $data = Validator::make(['body' => $body], ['body' => ['required', 'string', 'max:2000']])->validate();

        $comment = TaskComment::create([
            'task_id' => $task->id,
            'user_id' => $actor->id,
            'body' => trim($data['body']),
        ]);

        DB::afterCommit(fn () => event(new TaskActivity($task, 'commented', $actor, ['comment_id' => $comment->id])));

        return $comment;
    }

    /** @return array<int, array{id: int, user: array{id: int, name: string}, body: string, created_at: string}> */
    public function list(Task $task, User $viewer): array
    {
        if (! $this->hierarchy->canViewTaskDetails($viewer, $task)) {
            throw BusinessRuleException::make('forbidden', 'Accès refusé.', [], 403);
        }

        return $task->comments()
            ->with('user:id,first_name,last_name')
            ->orderBy('id')
            ->get()
            ->map(fn (TaskComment $c) => [
                'id' => $c->id,
                'user' => ['id' => $c->user_id, 'name' => $c->user->full_name],
                'body' => $c->body,
                'created_at' => $c->created_at->toIso8601String(),
            ])->all();
    }
}