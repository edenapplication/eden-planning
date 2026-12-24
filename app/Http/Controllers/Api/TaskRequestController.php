<?php

namespace App\Http\Controllers\Api;

use App\Models\TaskExtensionRequest;
use App\Models\TaskTransferRequest;
use App\Services\TaskRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskRequestController extends ApiController
{
    public function __construct(private TaskRequestService $requests)
    {
    }

    // ----------------------------------------------------------------- Transferts

    public function requestTransfer(Request $request, int $task): JsonResponse
    {
        $data = $request->validate([
            'to_user_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $this->requests->requestTransfer(
            $this->task($request, $task),
            $request->user(),
            (int) $data['to_user_id'],
            $data['reason'],
        );

        return $this->taskResponse($task, $request, 201);
    }

    /** Décision du demandeur ; pour une tâche déjà commencée, fournir un nouveau créneau ou une échéance. */
    public function decideTransfer(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'planned_start_at' => ['nullable', 'date'],
            'planned_end_at' => ['nullable', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'due_at' => ['nullable', 'date'],
        ]);

        $transfer = TaskTransferRequest::findOrFail($id);
        $this->task($request, $transfer->task_id);

        $this->requests->decideTransfer(
            $transfer,
            $request->user(),
            $request->boolean('approve'),
            $data['reason'] ?? null,
            array_filter($request->only(['planned_start_at', 'planned_end_at', 'duration_minutes', 'due_at']), fn ($v) => $v !== null),
            $this->options($request),
            $this->version($request),
        );

        return $this->taskResponse($transfer->task_id, $request);
    }

    public function cancelTransfer(Request $request, int $id): JsonResponse
    {
        $transfer = TaskTransferRequest::findOrFail($id);
        $this->task($request, $transfer->task_id);

        $this->requests->cancelTransfer($transfer, $request->user());

        return $this->taskResponse($transfer->task_id, $request);
    }

    // -------------------------------------------------------------- Prolongations

    public function requestExtension(Request $request, int $task): JsonResponse
    {
        $data = $request->validate([
            'proposed_due_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $this->requests->requestExtension(
            $this->task($request, $task),
            $request->user(),
            $data['proposed_due_at'],
            $data['reason'],
        );

        return $this->taskResponse($task, $request, 201);
    }

    public function decideExtension(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $extension = TaskExtensionRequest::findOrFail($id);
        $this->task($request, $extension->task_id);

        $this->requests->decideExtension(
            $extension,
            $request->user(),
            $request->boolean('approve'),
            $data['reason'] ?? null,
            $this->version($request),
        );

        return $this->taskResponse($extension->task_id, $request);
    }

    public function cancelExtension(Request $request, int $id): JsonResponse
    {
        $extension = TaskExtensionRequest::findOrFail($id);
        $this->task($request, $extension->task_id);

        $this->requests->cancelExtension($extension, $request->user());

        return $this->taskResponse($extension->task_id, $request);
    }
}