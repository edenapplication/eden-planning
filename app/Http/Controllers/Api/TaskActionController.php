<?php

namespace App\Http\Controllers\Api;

use App\Services\TaskLifecycleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskActionController extends ApiController
{
    public function __construct(private TaskLifecycleService $lifecycle)
    {
    }

    public function accept(Request $request, int $task): JsonResponse
    {
        $data = $request->validate(['estimated_minutes' => ['nullable', 'integer', 'min:1', 'max:100000']]);

        $this->lifecycle->accept(
            $this->task($request, $task),
            $request->user(),
            $data['estimated_minutes'] ?? null,
            $this->version($request),
        );

        return $this->taskResponse($task, $request);
    }

    public function reject(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->reject($this->task($request, $task), $request->user(), $this->reason($request), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    public function start(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->start($this->task($request, $task), $request->user(), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    public function pause(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->pause($this->task($request, $task), $request->user(), $this->reason($request), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    public function resume(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->resume($this->task($request, $task), $request->user(), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    public function complete(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->complete($this->task($request, $task), $request->user(), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    public function suspend(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->suspend($this->task($request, $task), $request->user(), $this->reason($request), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    public function liftSuspension(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->liftSuspension($this->task($request, $task), $request->user(), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    public function cancel(Request $request, int $task): JsonResponse
    {
        $this->lifecycle->cancel($this->task($request, $task), $request->user(), $this->reason($request), $this->version($request));

        return $this->taskResponse($task, $request);
    }

    /** Réattribution : tâche refusée, expirée, planifiée ou en pause. Nouveau créneau ou échéance si besoin. */
    public function reassign(Request $request, int $task): JsonResponse
    {
        $data = $request->validate([
            'assignee_id' => ['required', 'integer', 'exists:users,id'],
            'planned_start_at' => ['nullable', 'date'],
            'planned_end_at' => ['nullable', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'due_at' => ['nullable', 'date'],
        ]);

        $this->lifecycle->reassign(
            $this->task($request, $task),
            $request->user(),
            (int) $data['assignee_id'],
            array_filter($request->only(['planned_start_at', 'planned_end_at', 'duration_minutes', 'due_at']), fn ($v) => $v !== null),
            $this->options($request),
            $this->version($request),
        );

        return $this->taskResponse($task, $request);
    }

    private function reason(Request $request): string
    {
        return (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']])['reason'];
    }
}