<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Enums\ScheduleExceptionType;
use App\Enums\TaskStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Holiday;
use App\Models\ScheduleException;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AuditService;
use App\Services\NotificationService;
use App\Services\PlanningService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminPlanningController extends ApiController
{
    public function __construct(
        private PlanningService $planning,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {
    }

    // ---------------------------------------------------------------- Horaires

    public function schedules(): JsonResponse
    {
        $rows = WorkSchedule::with('days')->withCount('users')->orderBy('name')->get()
            ->map(fn (WorkSchedule $s) => $this->scheduleRow($s))->all();

        return response()->json(['data' => $rows]);
    }

    public function storeSchedule(Request $request): JsonResponse
    {
        $data = $this->validatedSchedule($request, null);

        $schedule = DB::transaction(function () use ($data) {
            $schedule = WorkSchedule::create(['name' => trim($data['name'])]);
            $this->saveDays($schedule, $data['days']);

            return $schedule;
        });

        $this->audit->log('admin.schedule_created', $schedule, ['name' => $schedule->name]);

        return response()->json(['data' => $this->scheduleRow($schedule->fresh(['days']))], 201);
    }

    public function updateSchedule(Request $request, int $id): JsonResponse
    {
        $schedule = WorkSchedule::findOrFail($id);
        $data = $this->validatedSchedule($request, $schedule->id);

        DB::transaction(function () use ($schedule, $data) {
            $schedule->update(['name' => trim($data['name'])]);
            $this->saveDays($schedule, $data['days']);
        });

        $this->audit->log('admin.schedule_updated', $schedule, ['name' => $schedule->name]);

        return response()->json(['data' => $this->scheduleRow($schedule->fresh(['days']))]);
    }

    public function destroySchedule(int $id): JsonResponse
    {
        $schedule = WorkSchedule::findOrFail($id);

        if ($schedule->users()->exists()) {
            throw BusinessRuleException::make('in_use', 'Cet horaire est utilisé par des collaborateurs : changez d\'abord leur horaire.', [], 409);
        }

        $name = $schedule->name;
        $schedule->delete();
        $this->audit->log('admin.schedule_deleted', null, ['name' => $name]);

        return response()->json(['data' => ['ok' => true]]);
    }

    private function validatedSchedule(Request $request, ?int $ignoreId): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('work_schedules', 'name')->ignore($ignoreId)],
            'days' => ['required', 'array', 'size:7'],
            'days.*.weekday' => ['required', 'integer', 'between:1,7', 'distinct'],
            'days.*.is_working' => ['required', 'boolean'],
            'days.*.start_time' => ['nullable', 'date_format:H:i'],
            'days.*.end_time' => ['nullable', 'date_format:H:i'],
            'days.*.break_start' => ['nullable', 'date_format:H:i'],
            'days.*.break_end' => ['nullable', 'date_format:H:i'],
        ]);

        foreach ($data['days'] as $i => $d) {
            if (! $d['is_working']) {
                continue;
            }

            $fail = fn (string $field, string $message) => throw ValidationException::withMessages(["days.{$i}.{$field}" => $message]);

            if (empty($d['start_time']) || empty($d['end_time'])) {
                $fail('start_time', 'Indiquez l\'heure de début et de fin des jours travaillés.');
            }
            if ($d['end_time'] <= $d['start_time']) {
                $fail('end_time', 'La fin de journée doit être après le début.');
            }

            $hasBreak = ! empty($d['break_start']) || ! empty($d['break_end']);

            if ($hasBreak) {
                if (empty($d['break_start']) || empty($d['break_end'])) {
                    $fail('break_start', 'Indiquez le début et la fin de la pause, ou aucune des deux.');
                }
                if ($d['break_end'] <= $d['break_start'] || $d['break_start'] < $d['start_time'] || $d['break_end'] > $d['end_time']) {
                    $fail('break_start', 'La pause doit être comprise dans la journée de travail.');
                }
            }
        }

        return $data;
    }

    private function saveDays(WorkSchedule $schedule, array $days): void
    {
        foreach ($days as $d) {
            $working = (bool) $d['is_working'];

            $schedule->days()->updateOrCreate(
                ['weekday' => (int) $d['weekday']],
                [
                    'is_working' => $working,
                    'start_time' => $working ? $d['start_time'] . ':00' : null,
                    'end_time' => $working ? $d['end_time'] . ':00' : null,
                    'break_start' => $working && ! empty($d['break_start']) ? $d['break_start'] . ':00' : null,
                    'break_end' => $working && ! empty($d['break_end']) ? $d['break_end'] . ':00' : null,
                ],
            );
        }
    }

    private function scheduleRow(WorkSchedule $s): array
    {
        $time = fn ($v) => $v ? substr((string) $v, 0, 5) : null;

        return [
            'id' => $s->id,
            'name' => $s->name,
            'users_count' => $s->users_count ?? $s->users()->count(),
            'days' => $s->days->sortBy('weekday')->values()->map(fn ($d) => [
                'weekday' => $d->weekday,
                'is_working' => (bool) $d->is_working,
                'start_time' => $time($d->start_time),
                'end_time' => $time($d->end_time),
                'break_start' => $time($d->break_start),
                'break_end' => $time($d->break_end),
            ])->all(),
        ];
    }

    // ---------------------------------------------------------------- Congés et absences

    public function absences(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => ['nullable', 'integer']]);

        $rows = ScheduleException::with('user:id,first_name,last_name')
            ->where('ends_at', '>', now()->subDays(30))
            ->when(! empty($data['user_id']), fn ($q) => $q->where('user_id', (int) $data['user_id']))
            ->orderBy('starts_at')
            ->limit(300)
            ->get()
            ->map(fn (ScheduleException $e) => [
                'id' => $e->id,
                'user' => ['id' => $e->user_id, 'name' => $e->user->full_name],
                'type' => ['value' => $e->type->value, 'label' => $e->type->label()],
                'starts_at' => $this->presenter()->iso($e->starts_at),
                'ends_at' => $this->presenter()->iso($e->ends_at),
                'reason' => $e->reason,
            ])->all();

        return response()->json(['data' => $rows]);
    }

    public function storeAbsence(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'type' => ['required', Rule::enum(ScheduleExceptionType::class)],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $user = User::findOrFail($data['user_id']);
        $start = $this->planning->parse($data['starts_at']);
        $end = $this->planning->parse($data['ends_at']);

        if ($end <= $start) {
            throw ValidationException::withMessages(['ends_at' => 'La fin doit être après le début.']);
        }

        if ($end->getTimestamp() - $start->getTimestamp() > 366 * 86400) {
            throw ValidationException::withMessages(['ends_at' => 'Une absence ne peut pas dépasser un an.']);
        }

        if (ScheduleException::where('user_id', $user->id)->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists()) {
            throw ValidationException::withMessages(['starts_at' => 'Une absence est déjà enregistrée sur cette période pour ce collaborateur.']);
        }

        $exception = ScheduleException::create([
            'user_id' => $user->id,
            'type' => ScheduleExceptionType::from($data['type']),
            'starts_at' => $start,
            'ends_at' => $end,
            'reason' => $data['reason'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        $affected = $this->notifyImpact($exception, $user, $start, $end);

        $this->audit->log('admin.absence_created', $exception, ['user_id' => $user->id, 'type' => $data['type'], 'affected_tasks' => $affected]);

        return response()->json(['data' => ['id' => $exception->id, 'affected_tasks' => $affected]], 201);
    }

    public function destroyAbsence(int $id): JsonResponse
    {
        $exception = ScheduleException::findOrFail($id);
        $this->audit->log('admin.absence_deleted', $exception, ['user_id' => $exception->user_id]);
        $exception->delete();

        return response()->json(['data' => ['ok' => true]]);
    }

    /** Prévient les demandeurs des tâches planifiées pendant l'absence ; rien n'est déplacé automatiquement. */
    private function notifyImpact(ScheduleException $exception, User $user, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $tasks = Task::with('requester')
            ->where('assignee_id', $user->id)
            ->whereIn('status', [
                TaskStatus::PendingAcceptance->value, TaskStatus::Scheduled->value,
                TaskStatus::InProgress->value, TaskStatus::Paused->value,
            ])
            ->where('planning_mode', 'fixed_slot')
            ->where('planned_start_at', '<', $end)
            ->where('planned_end_at', '>', $start)
            ->limit(100)
            ->get();

        $period = $this->notifications->when($start) . ' au ' . $this->notifications->when($end->subMinute());

        foreach ($tasks as $task) {
            if ($task->requester_id === $user->id) {
                continue;
            }

            $this->notifications->notify(
                $task->requester,
                NotificationType::ScheduleImpact,
                'Planning impacté',
                "{$user->full_name} sera indisponible ({$exception->type->label()}) du {$period} : {$this->notifications->taskLabel($task)} est planifiée sur cette période. Replanifiez ou réattribuez-la.",
                $task,
                [],
                "schedule_impact:{$exception->id}:{$task->id}",
            );
        }

        return $tasks->count();
    }

    // ---------------------------------------------------------------- Jours fériés

    public function holidays(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);
        $year = (int) ($data['year'] ?? CarbonImmutable::now($this->planning->timezone())->year);

        $row = fn (Holiday $h) => ['id' => $h->id, 'date' => $h->date->toDateString(), 'name' => $h->name, 'is_recurring' => (bool) $h->is_recurring];

        return response()->json(['data' => [
            'year' => $year,
            'recurring' => Holiday::where('is_recurring', true)->get()
                ->sortBy(fn (Holiday $h) => $h->date->format('md'))->values()->map($row)->all(),
            'oneoff' => Holiday::where('is_recurring', false)->whereYear('date', $year)->orderBy('date')->get()->map($row)->all(),
        ]]);
    }

    public function storeHoliday(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', Rule::unique('holidays', 'date')],
            'name' => ['required', 'string', 'max:150'],
            'is_recurring' => ['nullable', 'boolean'],
        ], ['date.unique' => 'Un jour férié existe déjà à cette date.']);

        $holiday = Holiday::create([
            'date' => $data['date'],
            'name' => trim($data['name']),
            'is_recurring' => (bool) ($data['is_recurring'] ?? false),
        ]);

        $this->audit->log('admin.holiday_created', $holiday, ['date' => $data['date'], 'name' => $holiday->name]);

        return response()->json(['data' => ['id' => $holiday->id]], 201);
    }

    public function destroyHoliday(int $id): JsonResponse
    {
        $holiday = Holiday::findOrFail($id);
        $this->audit->log('admin.holiday_deleted', $holiday, ['date' => $holiday->date->toDateString(), 'name' => $holiday->name]);
        $holiday->delete();

        return response()->json(['data' => ['ok' => true]]);
    }
}