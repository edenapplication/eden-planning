<?php

namespace App\Services;

use App\Enums\TaskStatus;
use App\Enums\TaskVisibility;
use App\Models\Holiday;
use App\Models\ScheduleException;
use App\Models\Task;
use App\Models\User;
use App\Support\TaskPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lecture des tâches : la visibilité est appliquée dans la requête SQL elle-même,
 * pour qu'une tâche qu'on ne peut pas voir n'arrive jamais jusqu'à la réponse.
 */
class TaskQueryService
{
    public function __construct(
        private HierarchyService $hierarchy,
        private TaskPresenter $presenter,
    ) {
    }

    /**
     * Filtres : scope (all, assigned, requested, team), status[], priority, assignee_id, requester_id,
     * category_id, from, to (CarbonImmutable, sur l'échéance), q, sort, direction, per_page.
     */
    public function paginate(User $viewer, array $f): LengthAwarePaginator
    {
        $query = Task::query()->with(['requester', 'assignee', 'category']);

        $this->visibleWithDetails($query, $viewer);

        $scope = $f['scope'] ?? 'all';

        switch ($scope) {
            case 'assigned':
                $query->where('assignee_id', $viewer->id);
                break;
            case 'requested':
                $query->where('requester_id', $viewer->id)->where('assignee_id', '!=', $viewer->id);
                break;
            case 'team':
                $query->where('assignee_id', '!=', $viewer->id)
                    ->whereHas('assignee', fn ($a) => $a->where('hierarchy_level', '>', $viewer->hierarchy_level));
                break;
        }

        if (! empty($f['status'])) {
            $query->whereIn('status', $f['status']);
        }
        if (! empty($f['priority'])) {
            $query->where('priority', $f['priority']);
        }
        if (! empty($f['assignee_id'])) {
            $query->where('assignee_id', (int) $f['assignee_id']);
        }
        if (! empty($f['requester_id'])) {
            $query->where('requester_id', (int) $f['requester_id']);
        }
        if (! empty($f['category_id'])) {
            $query->where('category_id', (int) $f['category_id']);
        }
        if (! empty($f['from'])) {
            $query->where('due_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->where('due_at', '<', $f['to']);
        }
        if (! empty($f['q'])) {
            $query->where('title', 'like', '%' . addcslashes($f['q'], '%_\\') . '%');
        }

        // Dans « Mes tâches », les tâches ouvertes passées en priorité par un supérieur viennent en premier
        if ($scope === 'assigned') {
            $open = collect([
                TaskStatus::PendingAcceptance, TaskStatus::Scheduled, TaskStatus::InProgress,
                TaskStatus::Paused, TaskStatus::Suspended,
            ])->map(fn (TaskStatus $s) => "'{$s->value}'")->implode(',');

            $query->orderByRaw("CASE WHEN is_priority = 1 AND status IN ({$open}) THEN 0 ELSE 1 END");
        }

        $sort = in_array($f['sort'] ?? '', ['due_at', 'planned_start_at', 'created_at'], true) ? $f['sort'] : 'due_at';
        $direction = ($f['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $perPage = min(50, max(1, (int) ($f['per_page'] ?? 20)));

        return $query->orderBy($sort, $direction)->orderBy('id')->paginate($perPage);
    }

    /**
     * Agenda de collaborateurs visibles : créneaux fixes et échéances de la période.
     * Les tâches confidentielles d'autrui sont réduites à un créneau « Occupé ».
     *
     * @param  array<int, int>  $userIds
     */
    public function agenda(User $viewer, CarbonImmutable $from, CarbonImmutable $to, array $userIds = [], bool $includeClosed = false): array
    {
        $visible = $this->hierarchy->visibleUsers($viewer)->active()->pluck('id')->all();
        $ids = array_values(array_intersect($userIds !== [] ? $userIds : [$viewer->id], $visible));

        $closed = [
            TaskStatus::Completed->value, TaskStatus::Cancelled->value,
            TaskStatus::Rejected->value, TaskStatus::Expired->value,
        ];

        $tasks = Task::query()
            ->with(['requester', 'assignee', 'category'])
            ->whereIn('assignee_id', $ids)
            ->when(! $includeClosed, fn (Builder $q) => $q->whereNotIn('status', $closed))
            ->where(function (Builder $q) use ($from, $to) {
                $q->where(fn ($s) => $s->where('planning_mode', 'fixed_slot')
                    ->where('planned_start_at', '<', $to)
                    ->where('planned_end_at', '>', $from))
                    ->orWhere(fn ($d) => $d->where('planning_mode', 'deadline')
                        ->where('due_at', '>=', $from)
                        ->where('due_at', '<', $to));
            })
            ->orderBy('planned_start_at')
            ->orderBy('due_at')
            ->get();

        $items = $tasks
            ->map(fn (Task $t) => $this->presenter->forViewer($t, $viewer))
            ->filter()
            ->values()
            ->all();

        $absences = ScheduleException::whereIn('user_id', $ids)
            ->where('starts_at', '<', $to)
            ->where('ends_at', '>', $from)
            ->get()
            ->map(fn (ScheduleException $e) => [
                'user_id' => $e->user_id,
                'type' => ['value' => $e->type->value, 'label' => $e->type->label()],
                'starts_at' => $this->presenter->iso($e->starts_at),
                'ends_at' => $this->presenter->iso($e->ends_at),
            ])->all();

        $tz = config('app.display_timezone', 'Africa/Douala');

        $holidays = Holiday::whereBetween('date', [
            $from->setTimezone($tz)->toDateString(),
            $to->setTimezone($tz)->toDateString(),
        ])->orderBy('date')->get()
            ->map(fn (Holiday $h) => ['date' => $h->date->toDateString(), 'name' => $h->name])
            ->all();

        return [
            'from' => $this->presenter->iso($from),
            'to' => $this->presenter->iso($to),
            'users' => User::whereIn('id', $ids)->get()->map(fn (User $u) => $this->presenter->person($u))->all(),
            'tasks' => $items,
            'absences' => $absences,
            'holidays' => $holidays,
        ];
    }

    /** Miroir SQL de HierarchyService::canViewTaskDetails. */
    private function visibleWithDetails(Builder $query, User $viewer): void
    {
        $query->where(function (Builder $w) use ($viewer) {
            $w->where('requester_id', $viewer->id)
                ->orWhere('assignee_id', $viewer->id)
                ->orWhereHas('shares', fn ($s) => $s->where('user_id', $viewer->id))
                ->orWhere(function (Builder $n) use ($viewer) {
                    $n->where('visibility', TaskVisibility::Normal->value)
                        ->whereHas('assignee', fn ($a) => $a->where('hierarchy_level', '>', $viewer->hierarchy_level));
                });
        });
    }
}