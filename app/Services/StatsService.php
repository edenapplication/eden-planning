<?php

namespace App\Services;

use App\Enums\Appreciation;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\TaskEvaluation;
use App\Models\TaskPause;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Statistiques sur les tâches dont l'échéance tombe dans la période.
 * Seuls des totaux sont calculés : jamais de titre ni de contenu de tâche.
 */
class StatsService
{
    private const OPEN = "('pending_acceptance','scheduled','in_progress','paused','suspended')";

    public function __construct(
        private HierarchyService $hierarchy,
        private PlanningService $planning,
    ) {
    }

    /** @return \Illuminate\Support\Collection<int, User> collaborateurs dont le demandeur peut voir les statistiques */
    public function scopeUsers(User $viewer)
    {
        return $this->hierarchy->statsUsers($viewer)->orderBy('last_name')->orderBy('first_name')->get()->keyBy('id');
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, user_ids?: array, category_id?: ?int, exclude_personal?: bool}  $f
     */
    public function compute(User $viewer, array $f): array
    {
        $scope = $this->scopeUsers($viewer);
        $ids = $scope->keys()->map(fn ($i) => (int) $i)->all();

        if (! empty($f['user_ids'])) {
            $ids = array_values(array_intersect($ids, array_map('intval', $f['user_ids'])));
        }

        $filters = ['category_id' => $f['category_id'] ?? null, 'exclude_personal' => ! empty($f['exclude_personal'])];

        $byUserRaw = $this->raw('assignee_id', $ids, $f['from'], $f['to'], $filters);
        $byCategoryRaw = $this->raw('category_id', $ids, $f['from'], $f['to'], $filters);

        $byUser = [];

        foreach ($scope as $id => $user) {
            $raw = $byUserRaw[(string) $id] ?? null;

            if (! $raw || $raw['total'] === 0) {
                continue;
            }

            $byUser[] = [
                'user' => ['id' => $user->id, 'name' => $user->full_name, 'job_title' => $user->job_title, 'hierarchy_level' => $user->hierarchy_level],
                'stats' => $this->finish($raw),
            ];
        }

        $names = TaskCategory::pluck('name', 'id');
        $byCategory = [];

        foreach ($byCategoryRaw as $key => $raw) {
            $byCategory[] = [
                'id' => $key === 'none' ? null : (int) $key,
                'name' => $key === 'none' ? 'Sans catégorie' : ($names[(int) $key] ?? 'Catégorie supprimée'),
                'stats' => $this->finish($raw),
            ];
        }

        usort($byCategory, fn ($a, $b) => ($a['id'] === null) <=> ($b['id'] === null) ?: strcasecmp($a['name'], $b['name']));

        $categoryName = $filters['category_id'] ? ($names[$filters['category_id']] ?? null) : null;

        return [
            'period' => [
                'from_date' => $this->planning->toLocal($f['from'])->toDateString(),
                'to_date' => $this->planning->toLocal($f['to']->subSecond())->toDateString(), // fin incluse
            ],
            'filters' => [
                'category' => $categoryName,
                'exclude_personal' => $filters['exclude_personal'],
                'users_count' => count($ids),
            ],
            'totals' => $this->finish($this->combine($byUserRaw)),
            'by_user' => $byUser,
            'by_category' => $byCategory,
            'scope_users' => $scope->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name])->values()->all(),
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    // ---------------------------------------------------------------- Requêtes

    /** Tâches de la période pour les collaborateurs choisis. La requête doit exposer la table « tasks ». */
    private function scoped(Builder $query, array $ids, CarbonImmutable $from, CarbonImmutable $to, array $filters): Builder
    {
        return $query
            ->whereIn('tasks.assignee_id', $ids)
            ->where('tasks.due_at', '>=', $from)
            ->where('tasks.due_at', '<', $to)
            ->when($filters['category_id'], fn (Builder $q, $id) => $q->where('tasks.category_id', $id))
            ->when($filters['exclude_personal'], fn (Builder $q) => $q->whereColumn('tasks.requester_id', '!=', 'tasks.assignee_id'));
    }

    /** @return array<string, array> métriques brutes (additives) par collaborateur ou par catégorie */
    private function raw(string $column, array $ids, CarbonImmutable $from, CarbonImmutable $to, array $filters): array
    {
        // $column vient d'une liste interne fixe (assignee_id ou category_id), jamais de l'utilisateur
        $now = now()->utc()->format('Y-m-d H:i:s');
        $open = self::OPEN;
        $out = [];

        $rows = $this->scoped(Task::query(), $ids, $from, $to, $filters)
            ->selectRaw(
                "tasks.{$column} as g, COUNT(*) as total,
                 SUM(tasks.status = 'cancelled') as cancelled,
                 SUM(tasks.status = 'completed') as completed,
                 SUM(tasks.status = 'rejected') as rejected,
                 SUM(tasks.status = 'expired') as expired,
                 SUM(tasks.status IN {$open} AND tasks.due_at < ?) as overdue_open,
                 SUM(tasks.status IN {$open} AND tasks.due_at >= ?) as upcoming,
                 SUM(tasks.status = 'completed' AND tasks.actual_end_at <= tasks.due_at) as on_time,
                 SUM(tasks.status = 'completed' AND tasks.actual_end_at <= tasks.original_due_at) as on_time_original,
                 SUM(CASE WHEN tasks.status = 'completed' THEN COALESCE(TIMESTAMPDIFF(MINUTE, tasks.actual_start_at, tasks.actual_end_at), 0) ELSE 0 END) as gross_minutes,
                 SUM(CASE WHEN tasks.status <> 'cancelled' THEN COALESCE(tasks.estimated_minutes_assignee, tasks.estimated_minutes_requester, 0) ELSE 0 END) as estimated_minutes",
                [$now, $now],
            )
            ->groupBy("tasks.{$column}")
            ->get();

        foreach ($rows as $r) {
            $out[$this->key($r->g)] = array_merge($this->emptyMetrics(), [
                'total' => (int) $r->total,
                'cancelled' => (int) $r->cancelled,
                'completed' => (int) $r->completed,
                'rejected' => (int) $r->rejected,
                'expired' => (int) $r->expired,
                'overdue_open' => (int) $r->overdue_open,
                'upcoming' => (int) $r->upcoming,
                'on_time' => (int) $r->on_time,
                'on_time_original' => (int) $r->on_time_original,
                'gross_minutes' => (int) $r->gross_minutes,
                'estimated_minutes' => (int) $r->estimated_minutes,
            ]);
        }

        // Temps passé en pause ou suspension sur les tâches terminées
        $pauses = $this->scoped(TaskPause::query()->join('tasks', 'tasks.id', '=', 'task_pauses.task_id'), $ids, $from, $to, $filters)
            ->where('tasks.status', 'completed')
            ->whereNotNull('task_pauses.ended_at')
            ->selectRaw("tasks.{$column} as g, SUM(TIMESTAMPDIFF(MINUTE, task_pauses.started_at, task_pauses.ended_at)) as paused_minutes")
            ->groupBy("tasks.{$column}")
            ->get();

        foreach ($pauses as $r) {
            if (isset($out[$this->key($r->g)])) {
                $out[$this->key($r->g)]['paused_minutes'] = (int) $r->paused_minutes;
            }
        }

        $ratings = $this->scoped(TaskEvaluation::query()->join('tasks', 'tasks.id', '=', 'task_evaluations.task_id'), $ids, $from, $to, $filters)
            ->selectRaw("tasks.{$column} as g, task_evaluations.rating as rating, COUNT(*) as n")
            ->groupBy("tasks.{$column}", 'task_evaluations.rating')
            ->get();

        foreach ($ratings as $r) {
            $key = $this->key($r->g);

            if (isset($out[$key]) && isset($out[$key]['eval'][$r->rating])) {
                $out[$key]['eval'][$r->rating] = (int) $r->n;
            }
        }

        $missing = $this->scoped(Task::query(), $ids, $from, $to, $filters)
            ->where('tasks.status', 'completed')
            ->whereColumn('tasks.requester_id', '!=', 'tasks.assignee_id')
            ->whereDoesntHave('evaluation')
            ->selectRaw("tasks.{$column} as g, COUNT(*) as n")
            ->groupBy("tasks.{$column}")
            ->get();

        foreach ($missing as $r) {
            if (isset($out[$this->key($r->g)])) {
                $out[$this->key($r->g)]['not_evaluated'] = (int) $r->n;
            }
        }

        return $out;
    }

    private function key(mixed $value): string
    {
        return $value === null ? 'none' : (string) $value;
    }

    // ---------------------------------------------------------------- Calculs

    private function emptyMetrics(): array
    {
        return [
            'total' => 0, 'cancelled' => 0, 'completed' => 0, 'rejected' => 0, 'expired' => 0,
            'overdue_open' => 0, 'upcoming' => 0, 'on_time' => 0, 'on_time_original' => 0,
            'gross_minutes' => 0, 'estimated_minutes' => 0, 'paused_minutes' => 0, 'not_evaluated' => 0,
            'eval' => array_fill_keys(array_column(Appreciation::cases(), 'value'), 0),
        ];
    }

    /** @param array<string, array> $rows */
    private function combine(array $rows): array
    {
        $sum = $this->emptyMetrics();

        foreach ($rows as $row) {
            foreach ($sum as $key => $value) {
                if ($key === 'eval') {
                    foreach (array_keys($value) as $rating) {
                        $sum['eval'][$rating] += $row['eval'][$rating];
                    }
                } else {
                    $sum[$key] += $row[$key];
                }
            }
        }

        return $sum;
    }

    private function finish(array $m): array
    {
        $base = $m['total'] - $m['cancelled'] - $m['upcoming'];
        $actual = max(0, $m['gross_minutes'] - $m['paused_minutes']);
        $evaluated = array_sum($m['eval']);

        $scoreSum = 0;

        foreach (Appreciation::cases() as $case) {
            $scoreSum += $case->score() * $m['eval'][$case->value];
        }

        return [
            'total' => $m['total'],
            'base' => $base,
            'completed' => $m['completed'],
            'completion_rate' => $this->pct($m['completed'], $base),
            'on_time' => $m['on_time'],
            'on_time_rate' => $this->pct($m['on_time'], $m['completed']),
            'on_time_original_rate' => $this->pct($m['on_time_original'], $m['completed']),
            'overdue_open' => $m['overdue_open'],
            'rejected' => $m['rejected'],
            'expired' => $m['expired'],
            'upcoming' => $m['upcoming'],
            'cancelled' => $m['cancelled'],
            'actual_minutes' => $actual,
            'avg_minutes' => $m['completed'] > 0 ? (int) round($actual / $m['completed']) : null,
            'estimated_minutes' => $m['estimated_minutes'],
            'evaluated' => $evaluated,
            'not_evaluated' => $m['not_evaluated'],
            'avg_rating' => $evaluated > 0 ? round($scoreSum / $evaluated, 2) : null,
            'ratings' => $m['eval'],
        ];
    }

    private function pct(int $part, int $whole): ?float
    {
        return $whole > 0 ? round(100 * $part / $whole, 1) : null;
    }
}