<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Services\HierarchyService;
use App\Services\PlanningService;
use App\Support\TaskPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class ApiController extends Controller
{
    protected function presenter(): TaskPresenter
    {
        return app(TaskPresenter::class);
    }

    /**
     * 404 (et non 403) si l'utilisateur ne peut pas voir le détail :
     * l'existence d'une tâche confidentielle n'est pas révélée.
     */
    protected function task(Request $request, int $id): Task
    {
        $task = Task::with(['requester', 'assignee', 'category'])->findOrFail($id);

        if (! app(HierarchyService::class)->canViewTaskDetails($request->user(), $task)) {
            abort(404);
        }

        return $task;
    }

    protected function version(Request $request): ?int
    {
        return $request->filled('version') ? (int) $request->input('version') : null;
    }

    protected function options(Request $request): array
    {
        return [
            'force' => $request->boolean('force'),
            'acknowledge_warnings' => $request->boolean('acknowledge_warnings'),
        ];
    }

    protected function taskResponse(int $id, Request $request, int $status = 200): JsonResponse
    {
        $task = Task::with(['requester', 'assignee', 'category', 'shares.user', 'evaluation'])->findOrFail($id);

        return response()->json(['data' => $this->presenter()->detail($task, $request->user())], $status);
    }

    /** Dates reçues en heure locale (Africa/Douala) ; une date seule en fin de plage inclut tout le jour. */
    protected function parseDate(string $value, bool $endOfRange = false): CarbonImmutable
    {
        $date = app(PlanningService::class)->parse($value);

        return $endOfRange && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $date->addDay() : $date;
    }
}