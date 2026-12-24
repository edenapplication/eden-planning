<?php

namespace App\Http\Controllers\Api;

use App\Services\TaskCommentService;
use App\Services\TaskSharingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskCollaborationController extends ApiController
{
    public function comments(Request $request, int $task, TaskCommentService $comments): JsonResponse
    {
        return response()->json(['data' => $comments->list($this->task($request, $task), $request->user())]);
    }

    public function addComment(Request $request, int $task, TaskCommentService $comments): JsonResponse
    {
        $comment = $comments->add(
            $this->task($request, $task),
            $request->user(),
            (string) $request->input('body'),
        )->load('user');

        return response()->json(['data' => [
            'id' => $comment->id,
            'user' => ['id' => $comment->user_id, 'name' => $comment->user->full_name],
            'body' => $comment->body,
            'created_at' => $this->presenter()->iso($comment->created_at),
        ]], 201);
    }

    /** Ajoute des personnes autorisées à voir une tâche confidentielle (demandeur uniquement). */
    public function share(Request $request, int $task, TaskSharingService $sharing): JsonResponse
    {
        $data = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:50'],
            'user_ids.*' => ['integer'],
        ]);

        $sharing->share($this->task($request, $task), $request->user(), $data['user_ids']);

        return $this->taskResponse($task, $request);
    }

    public function unshare(Request $request, int $task, int $user, TaskSharingService $sharing): JsonResponse
    {
        $sharing->unshare($this->task($request, $task), $request->user(), $user);

        return $this->taskResponse($task, $request);
    }
}