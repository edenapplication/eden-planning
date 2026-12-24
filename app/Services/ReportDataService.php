<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** Rassemble les données d'un rapport : statistiques, période précédente, et quelques listes de tâches. */
class ReportDataService
{
    private const OPEN = ['pending_acceptance', 'scheduled', 'in_progress', 'paused', 'suspended'];

    public function __construct(private StatsService $stats)
    {
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, user_ids?: array, category_id?: ?int, exclude_personal?: bool, include_titles?: bool}  $p
     */
    public function collect(User $viewer, array $p): array
    {
        $filters = [
            'from' => $p['from'],
            'to' => $p['to'],
            'user_ids' => $p['user_ids'] ?? [],
            'category_id' => $p['category_id'] ?? null,
            'exclude_personal' => ! empty($p['exclude_personal']),
        ];

        $current = $this->stats->compute($viewer, $filters);

        // Période précédente de même durée, juste avant
        $length = $p['to']->getTimestamp() - $p['from']->getTimestamp();
        $previousFrom = CarbonImmutable::createFromTimestampUTC($p['from']->getTimestamp() - $length);
        $previous = $this->stats->compute($viewer, array_merge($filters, ['from' => $previousFrom, 'to' => $p['from']]));

        $people = collect($current['scope_users'])->pluck('name', 'id')->all();
        $ids = array_map('intval', array_keys($people));

        if (! empty($filters['user_ids'])) {
            $ids = array_values(array_intersect($ids, array_map('intval', $filters['user_ids'])));
        }

        $now = CarbonImmutable::now('UTC');

        $scoped = fn (): Builder => Task::query()
            ->whereIn('assignee_id', $ids)
            ->when($filters['category_id'], fn ($q, $c) => $q->where('category_id', $c))
            ->when($filters['exclude_personal'], fn ($q) => $q->whereColumn('requester_id', '!=', 'assignee_id'));

        // Les listes ne contiennent que des tâches non confidentielles que le demandeur peut voir
        $listable = fn (): Builder => $this->visible($scoped(), $viewer)->where('visibility', 'normal');

        $highlights = $delays = $upcoming = [];

        if (! empty($p['include_titles'])) {
            $highlights = $listable()->with('category')
                ->where('status', 'completed')
                ->where('due_at', '>=', $p['from'])->where('due_at', '<', $p['to'])
                ->orderByRaw("FIELD(priority, 'urgent', 'high', 'normal', 'low')")
                ->orderByDesc('actual_end_at')
                ->limit(10)->get()
                ->map(fn (Task $t) => [
                    'title' => Str::limit($t->title, 100, '…'),
                    'user_id' => $t->assignee_id,
                    'category' => $t->category?->name,
                    'priority' => $t->priority->label(),
                    'on_time' => $t->actual_end_at !== null && $t->actual_end_at <= $t->due_at,
                ])->all();

            $until = $p['to']->lessThan($now) ? $p['to'] : $now;

            $delays = $listable()
                ->whereIn('status', self::OPEN)
                ->where('due_at', '>=', $p['from'])->where('due_at', '<', $until)
                ->orderBy('due_at')
                ->limit(10)->get()
                ->map(fn (Task $t) => [
                    'title' => Str::limit($t->title, 100, '…'),
                    'user_id' => $t->assignee_id,
                    'due_at' => $this->iso($t->due_at),
                    'days_late' => max(0, (int) floor(($now->getTimestamp() - $t->due_at->getTimestamp()) / 86400)),
                ])->all();

            $upcoming = $listable()
                ->whereIn('status', self::OPEN)
                ->where('due_at', '>=', $now)->where('due_at', '<', $now->addDays(14))
                ->orderBy('due_at')
                ->limit(10)->get()
                ->map(fn (Task $t) => [
                    'title' => Str::limit($t->title, 100, '…'),
                    'user_id' => $t->assignee_id,
                    'due_at' => $this->iso($t->due_at),
                ])->all();
        }

        $upcomingCount = $scoped()
            ->whereIn('status', self::OPEN)
            ->where('due_at', '>=', $now)->where('due_at', '<', $now->addDays(14))
            ->count();

        return [
            'ids' => $ids,
            'people' => $people,
            'stats' => $current,
            'previous' => $previous['totals'],
            'previous_period' => $previous['period'],
            'highlights' => $highlights,
            'delays' => $delays,
            'upcoming' => $upcoming,
            'upcoming_count' => $upcomingCount,
        ];
    }

    /** Même règle que l'accès au détail d'une tâche (voir HierarchyService::canViewTaskDetails). */
    private function visible(Builder $query, User $viewer): Builder
    {
        return $query->where(function (Builder $w) use ($viewer) {
            $w->where('requester_id', $viewer->id)
                ->orWhere('assignee_id', $viewer->id)
                ->orWhereHas('shares', fn ($s) => $s->where('user_id', $viewer->id))
                ->orWhere(function (Builder $n) use ($viewer) {
                    $n->where('visibility', 'normal')
                        ->whereHas('assignee', fn ($a) => $a->where('hierarchy_level', '>', $viewer->hierarchy_level));
                });
        });
    }

    private function iso($date): string
    {
        return CarbonImmutable::instance($date)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}