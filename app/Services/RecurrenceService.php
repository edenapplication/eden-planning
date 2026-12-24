<?php

namespace App\Services;

use App\Enums\RecurrenceFrequency;
use App\Enums\TaskStatus;
use App\Enums\VoiceStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Setting;
use App\Models\TaskRecurrenceRule;
use App\Models\User;
use App\Models\VoiceTranscription;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Règles de récurrence : création, génération des occurrences (horizon glissant), arrêt.
 * Une occurrence en conflit, un jour férié ou un jour non travaillé sont sautés et signalés :
 * ils ne bloquent jamais le reste de la série.
 */
class RecurrenceService
{
    public function __construct(
        private TaskCreationService $tasks,
        private TaskLifecycleService $lifecycle,
        private HierarchyService $hierarchy,
        private PlanningService $planning,
    ) {
    }

    /**
     * @param  array  $taskData     titre, assignee_id, description, priorité, visibilité, shared_with...
     * @param  array  $recurrence   frequency, weekdays, starts_on, ends_on, start_time, duration_minutes, interval
     * @return array{rule: TaskRecurrenceRule, created: int, skipped: array, first_task_id: ?int}
     */
    public function createRule(
        User $requester,
        array $taskData,
        array $recurrence,
        ?int $voiceId = null,
        ?string $voiceText = null,
    ): array {
        Gate::forUser($requester)->authorize('create', \App\Models\Task::class);

        $r = Validator::make($recurrence, [
            'frequency' => ['required', Rule::enum(RecurrenceFrequency::class)],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'interval' => ['nullable', 'integer', 'between:1,12'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'start_time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'skip_non_working_days' => ['nullable', 'boolean'],
        ])->validate();

        $t = Validator::make($taskData, [
            'title' => ['required', 'string', 'max:200'],
            'assignee_id' => ['required', 'integer', Rule::exists('users', 'id')->where('status', 'active')],
        ])->validate();

        $frequency = RecurrenceFrequency::from($r['frequency']);
        $weekdays = collect($r['weekdays'] ?? [])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();

        if ($frequency === RecurrenceFrequency::SelectedWeekdays && $weekdays === []) {
            throw ValidationException::withMessages(['weekdays' => 'Indiquez au moins un jour de la semaine.']);
        }

        $assignee = User::findOrFail($t['assignee_id']);

        if (! $this->hierarchy->canAssign($requester, $assignee)) {
            throw BusinessRuleException::make(
                'assignment_forbidden',
                'Vous ne pouvez pas attribuer une tâche à un supérieur hiérarchique.',
                [],
                403,
            );
        }

        $startsOn = CarbonImmutable::parse($r['starts_on'], $this->planning->timezone());

        $rule = TaskRecurrenceRule::create([
            'requester_id' => $requester->id,
            'assignee_id' => $assignee->id,
            'template' => Arr::only($taskData, [
                'title', 'description', 'category_id', 'location', 'client_reference',
                'priority', 'visibility', 'shared_with',
            ]),
            'frequency' => $frequency,
            'interval_value' => $r['interval'] ?? 1,
            'weekdays' => $weekdays ?: null,
            'day_of_month' => $startsOn->day,
            'starts_on' => $r['starts_on'],
            'ends_on' => $r['ends_on'] ?? null,
            'start_time' => $r['start_time'] . ':00',
            'duration_minutes' => $r['duration_minutes'],
            'skip_non_working_days' => $r['skip_non_working_days'] ?? true,
            'status' => 'active',
        ]);

        $result = $this->generate($rule);

        if ($result['created'] === 0) {
            $rule->delete();

            throw BusinessRuleException::make(
                'recurrence_no_occurrence',
                'Aucune occurrence n\'a pu être planifiée.',
                ['skipped' => $result['skipped']],
            );
        }

        if ($voiceId !== null) {
            VoiceTranscription::where('id', $voiceId)
                ->where('user_id', $requester->id)
                ->update([
                    'task_id' => $result['first_task_id'],
                    'status' => VoiceStatus::Confirmed->value,
                    'final_text' => $voiceText,
                    'confirmed_at' => now(),
                ]);
        }

        return ['rule' => $rule->fresh()] + $result;
    }

    /**
     * Génère les occurrences manquantes jusqu'à l'horizon (60 jours par défaut).
     *
     * @return array{created: int, skipped: array<int, array{date: string, reason: string}>, first_task_id: ?int}
     */
    public function generate(TaskRecurrenceRule $rule, ?CarbonImmutable $until = null): array
    {
        $requester = $rule->requester;
        $assignee = $rule->assignee->load('workSchedule.days');

        if (! $requester->isActive() || ! $assignee->isActive()) {
            $rule->update(['status' => 'suspended']);

            return ['created' => 0, 'skipped' => [], 'first_task_id' => null];
        }

        $tz = $this->planning->timezone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $horizon = $until ?? $today->addDays((int) Setting::get('recurrence_horizon_days', 60));
        $startsOn = CarbonImmutable::parse($rule->starts_on->toDateString(), $tz);

        $from = $startsOn > $today ? $startsOn : $today;

        if ($rule->generated_until) {
            $afterGenerated = CarbonImmutable::parse($rule->generated_until->toDateString(), $tz)->addDay();
            $from = $afterGenerated > $from ? $afterGenerated : $from;
        }

        $created = 0;
        $skipped = [];
        $firstId = null;

        for ($day = $from; $day <= $horizon; $day = $day->addDay()) {
            if ($rule->ends_on && $day->toDateString() > $rule->ends_on->toDateString()) {
                break;
            }

            if (! $this->matches($rule, $day, $startsOn)) {
                continue;
            }

            if ($rule->tasks()->whereDate('occurrence_date', $day->toDateString())->exists()) {
                continue;
            }

            if ($rule->skip_non_working_days && ! $this->isWorkingDay($assignee, $day)) {
                $skipped[] = ['date' => $day->toDateString(), 'reason' => 'non_working_day'];
                continue;
            }

            $data = array_merge($rule->template ?? [], [
                'assignee_id' => $rule->assignee_id,
                'planning_mode' => 'fixed_slot',
                'planned_start_at' => $day->toDateString() . ' ' . substr($rule->start_time, 0, 5),
                'duration_minutes' => $rule->duration_minutes,
            ]);

            try {
                $task = $this->tasks->create($requester, $data, [
                    'acknowledge_warnings' => true,
                    'recurrence' => ['rule_id' => $rule->id, 'occurrence_date' => $day->toDateString()],
                ]);

                $created++;
                $firstId ??= $task->id;
            } catch (BusinessRuleException $e) {
                $skipped[] = ['date' => $day->toDateString(), 'reason' => $e->errorCode];
            } catch (ValidationException) {
                $skipped[] = ['date' => $day->toDateString(), 'reason' => 'invalid_or_past'];
            } catch (AuthorizationException) {
                $rule->update(['status' => 'suspended']);
                break;
            }
        }

        $update = ['generated_until' => $horizon->toDateString()];

        if ($rule->ends_on && $horizon->toDateString() >= $rule->ends_on->toDateString()) {
            $update['status'] = 'ended';
        }

        $rule->update($update);

        return ['created' => $created, 'skipped' => $skipped, 'first_task_id' => $firstId];
    }

    /** Arrête la série et annule les occurrences futures pas encore démarrées. */
    public function end(TaskRecurrenceRule $rule, User $actor): int
    {
        if ($rule->requester_id !== $actor->id) {
            throw BusinessRuleException::make('forbidden', 'Seul le demandeur peut arrêter cette récurrence.', [], 403);
        }

        $rule->update(['status' => 'ended']);

        $cancelled = 0;

        $rule->tasks()
            ->whereIn('status', [TaskStatus::PendingAcceptance->value, TaskStatus::Scheduled->value])
            ->where('planned_start_at', '>', now())
            ->get()
            ->each(function ($task) use ($actor, &$cancelled) {
                try {
                    $this->lifecycle->cancel($task, $actor, 'Récurrence terminée');
                    $cancelled++;
                } catch (BusinessRuleException) {
                    // déjà modifiée entre-temps
                }
            });

        return $cancelled;
    }

    private function isWorkingDay(User $assignee, CarbonImmutable $day): bool
    {
        if ($assignee->work_schedule_id === null) {
            return $day->dayOfWeekIso <= 5 && ! $this->planning->isHoliday($day);
        }

        return $this->planning->isWorkingDay($assignee, $day);
    }

    private function matches(TaskRecurrenceRule $rule, CarbonImmutable $day, CarbonImmutable $start): bool
    {
        $interval = max(1, (int) $rule->interval_value);
        $weekdays = $rule->weekdays ?? [];

        return match ($rule->frequency) {
            RecurrenceFrequency::Daily,
            RecurrenceFrequency::Custom => ($this->dayIndex($day) - $this->dayIndex($start)) % $interval === 0,

            RecurrenceFrequency::SelectedWeekdays => in_array($day->dayOfWeekIso, $weekdays, true)
                && $this->weeksBetween($start, $day) % $interval === 0,

            RecurrenceFrequency::Weekly,
            RecurrenceFrequency::Biweekly => $day->dayOfWeekIso === ($weekdays[0] ?? $start->dayOfWeekIso)
                && $this->weeksBetween($start, $day) % ($rule->frequency === RecurrenceFrequency::Biweekly ? 2 : $interval) === 0,

            RecurrenceFrequency::Monthly,
            RecurrenceFrequency::Quarterly,
            RecurrenceFrequency::Yearly => $this->monthlyMatch($rule, $day, $start, $interval),
        };
    }

    private function monthlyMatch(TaskRecurrenceRule $rule, CarbonImmutable $day, CarbonImmutable $start, int $interval): bool
    {
        $step = match ($rule->frequency) {
            RecurrenceFrequency::Quarterly => 3,
            RecurrenceFrequency::Yearly => 12,
            default => $interval,
        };

        $months = ($day->year - $start->year) * 12 + ($day->month - $start->month);
        $dayOfMonth = $rule->day_of_month ?: $start->day;

        return $months >= 0
            && $months % $step === 0
            && $day->day === min($dayOfMonth, $day->daysInMonth);
    }

    /** Numéro de jour depuis l'epoch (sur la date locale) : évite tout calcul de durée ambigu. */
    private function dayIndex(CarbonInterface $date): int
    {
        return intdiv(CarbonImmutable::parse($date->toDateString(), 'UTC')->getTimestamp(), 86400);
    }

    private function weeksBetween(CarbonInterface $start, CarbonInterface $day): int
    {
        $monday = fn (CarbonInterface $d) => $this->dayIndex($d) - ($d->dayOfWeekIso - 1);

        return intdiv($monday($day) - $monday($start), 7);
    }
}