<?php

namespace App\Http\Controllers\Api;

use App\Enums\TaskStatus;
use App\Models\TaskHistory;
use App\Services\RecurrenceService;
use App\Services\TaskCreationService;
use App\Services\TaskQueryService;
use App\Services\TaskUpdateService;
use App\Support\TaskInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskController extends ApiController
{
    public function index(Request $request, TaskQueryService $queries): JsonResponse
    {
        $v = $request->validate([
            'scope' => ['nullable', 'in:all,assigned,requested,team'],
            'status' => ['nullable'],
            'priority' => ['nullable', 'in:low,normal,high,urgent'],
            'assignee_id' => ['nullable', 'integer'],
            'requester_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'in:due_at,planned_start_at,created_at'],
            'direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $raw = $v['status'] ?? [];
        $statuses = collect(is_array($raw) ? $raw : explode(',', (string) $raw))
            ->map(fn ($s) => trim((string) $s))
            ->filter(fn ($s) => TaskStatus::tryFrom($s) !== null)
            ->values()->all();

        $page = $queries->paginate($request->user(), array_merge($v, [
            'status' => $statuses,
            'from' => isset($v['from']) ? $this->parseDate($v['from']) : null,
            'to' => isset($v['to']) ? $this->parseDate($v['to'], true) : null,
        ]));

        return response()->json([
            'data' => $page->getCollection()->map(fn ($t) => $this->presenter()->summary($t))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, int $task): JsonResponse
    {
        $this->task($request, $task);

        return $this->taskResponse($task, $request);
    }

    /** Création au clavier (la voix passe par /voix/{id}/confirmer, avec le même service). */
    public function store(Request $request, TaskCreationService $creation, RecurrenceService $recurrences): JsonResponse
    {
        $user = $request->user();
        $input = TaskInput::from($request);
        $recurrence = $request->input('recurrence');

        if (is_array($recurrence) && ! empty($recurrence['frequency'])) {
            $result = $recurrences->createRule($user, $input, $recurrence);

            return response()->json(['data' => [
                'rule_id' => $result['rule']->id,
                'first_task_id' => $result['first_task_id'],
                'created' => $result['created'],
                'skipped' => $result['skipped'],
            ]], 201);
        }

        $task = $creation->create($user, $input, $this->options($request));

        return $this->taskResponse($task->id, $request, 201);
    }

    /** Vérifie conflits, congés, jours fériés et charge sans rien enregistrer. */
    public function preview(Request $request, TaskCreationService $creation): JsonResponse
    {
        return response()->json(['data' => $creation->preview($request->user(), TaskInput::from($request))]);
    }

    public function update(Request $request, int $task, TaskUpdateService $updates): JsonResponse
    {
        $model = $this->task($request, $task);

        $updated = $updates->update(
            $model,
            $request->user(),
            TaskInput::editable($request),
            $this->options($request),
            $this->version($request),
        );

        return $this->taskResponse($updated->id, $request);
    }

    public function history(Request $request, int $task): JsonResponse
    {
        $model = $this->task($request, $task);
        $viewer = $request->user();

        $entries = TaskHistory::where('task_id', $model->id)
            ->with('actor')
            ->orderBy('id')
            ->get()
            ->map(fn (TaskHistory $h) => $this->presenter()->historyEntry($h, $viewer, $model))
            ->all();

        return response()->json(['data' => $entries]);
    }
}