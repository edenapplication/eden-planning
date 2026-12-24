<?php

namespace App\Http\Controllers\Api;

use App\Services\TaskReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskReviewController extends ApiController
{
    public function __construct(private TaskReviewService $reviews)
    {
    }

    public function evaluate(Request $request, int $task): JsonResponse
    {
        $this->reviews->evaluate(
            $this->task($request, $task),
            $request->user(),
            (string) $request->input('rating'),
            $request->input('comment'),
        );

        return $this->taskResponse($task, $request, 201);
    }

    public function editEvaluation(Request $request, int $task): JsonResponse
    {
        $this->reviews->editEvaluation(
            $this->task($request, $task),
            $request->user(),
            (string) $request->input('rating'),
            $request->input('comment'),
        );

        return $this->taskResponse($task, $request);
    }

    /** « À refaire » : uniquement avant évaluation. */
    public function rework(Request $request, int $task): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'new_due_at' => ['nullable', 'date'],
        ]);

        $this->reviews->requestRework(
            $this->task($request, $task),
            $request->user(),
            $data['reason'],
            $data['new_due_at'] ?? null,
            $this->version($request),
        );

        return $this->taskResponse($task, $request);
    }
}