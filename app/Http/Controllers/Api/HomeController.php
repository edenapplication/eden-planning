<?php

namespace App\Http\Controllers\Api;

use App\Enums\RequestStatus;
use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\TaskExtensionRequest;
use App\Models\TaskTransferRequest;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HomeController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $p = $this->presenter();
        $with = ['requester', 'assignee', 'category'];
        $summaries = fn ($tasks) => $tasks->map(fn (Task $t) => $p->summary($t))->all();

        $active = [TaskStatus::Scheduled->value, TaskStatus::InProgress->value, TaskStatus::Paused->value];

        $toAcceptQuery = fn () => Task::where('assignee_id', $user->id)
            ->where('requester_id', '!=', $user->id)
            ->where('status', TaskStatus::PendingAcceptance->value);

        $toEvaluateQuery = fn () => Task::where('requester_id', $user->id)
            ->where('assignee_id', '!=', $user->id)
            ->where('status', TaskStatus::Completed->value)
            ->whereDoesntHave('evaluation');

        // Les tâches passées en priorité par un supérieur viennent toujours en premier
        $inProgress = Task::with($with)
            ->where('assignee_id', $user->id)
            ->whereIn('status', [TaskStatus::InProgress->value, TaskStatus::Paused->value, TaskStatus::Suspended->value])
            ->orderByDesc('is_priority')
            ->orderBy('actual_start_at')->limit(10)->get();

        $toAccept = $toAcceptQuery()->with($with)
            ->orderByDesc('is_priority')
            ->orderByRaw('COALESCE(planned_start_at, due_at)')->limit(10)->get();

        // À faire dans les 7 jours, y compris ce qui aurait déjà dû commencer
        $limit = now()->addDays(7);
        $upcoming = Task::with($with)
            ->where('assignee_id', $user->id)
            ->where('status', TaskStatus::Scheduled->value)
            ->where(function ($q) use ($limit) {
                $q->where(fn ($s) => $s->where('planning_mode', 'fixed_slot')->where('planned_start_at', '<', $limit))
                    ->orWhere(fn ($d) => $d->where('planning_mode', 'deadline')->where('due_at', '<', $limit));
            })
            ->orderByDesc('is_priority')
            ->orderByRaw('COALESCE(planned_start_at, due_at)')->limit(10)->get();

        $toEvaluate = $toEvaluateQuery()->with($with)->orderByDesc('actual_end_at')->limit(10)->get();

        $ownTasks = fn ($q) => $q->where('requester_id', $user->id);

        $transfers = TaskTransferRequest::where('status', RequestStatus::Pending->value)
            ->whereHas('task', $ownTasks)
            ->with(['task' => fn ($q) => $q->with($with), 'fromUser', 'toUser'])
            ->latest('id')->limit(10)->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'task' => $p->summary($r->task),
                'from' => $p->person($r->fromUser),
                'to' => $p->person($r->toUser),
                'reason' => $r->reason,
                'created_at' => $p->iso($r->created_at),
            ])->all();

        $extensions = TaskExtensionRequest::where('status', RequestStatus::Pending->value)
            ->whereHas('task', $ownTasks)
            ->with(['task' => fn ($q) => $q->with($with), 'requester'])
            ->latest('id')->limit(10)->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'task' => $p->summary($r->task),
                'requested_by' => $p->person($r->requester),
                'reason' => $r->reason,
                'previous_due_at' => $p->iso($r->previous_due_at),
                'proposed_due_at' => $p->iso($r->proposed_due_at),
            ])->all();

        return response()->json(['data' => [
            'counts' => [
                'to_accept' => $toAcceptQuery()->count(),
                'overdue' => Task::where('assignee_id', $user->id)->whereIn('status', $active)->where('due_at', '<', now())->count(),
                'to_evaluate' => $toEvaluateQuery()->count(),
                'requests' => TaskTransferRequest::where('status', RequestStatus::Pending->value)->whereHas('task', $ownTasks)->count()
                    + TaskExtensionRequest::where('status', RequestStatus::Pending->value)->whereHas('task', $ownTasks)->count(),
                'unread_notifications' => UserNotification::where('user_id', $user->id)->whereNull('read_at')->count(),
            ],
            'in_progress' => $summaries($inProgress),
            'to_accept' => $summaries($toAccept),
            'upcoming' => $summaries($upcoming),
            'to_evaluate' => $summaries($toEvaluate),
            'transfers' => $transfers,
            'extensions' => $extensions,
        ]]);
    }
}