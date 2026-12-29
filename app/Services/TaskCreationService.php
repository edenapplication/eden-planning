<?php

namespace App\Services;

use App\Enums\PlanningMode;
use App\Enums\RequestStatus;
use App\Enums\TaskPriority;
use App\Enums\TaskSource;
use App\Enums\TaskStatus;
use App\Enums\TaskVisibility;
use App\Enums\VoiceStatus;
use App\Events\TaskCreated;
use App\Exceptions\BusinessRuleException;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskShare;
use App\Models\User;
use App\Models\VoiceTranscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Création d'une tâche. Le formulaire clavier et la confirmation vocale passent
 * tous deux par create() : mêmes validations, mêmes règles, même historique.
 */
class TaskCreationService
{
    public function __construct(
        private HierarchyService $hierarchy,
        private PlanningService $planning,
        private TaskHistoryService $history,
    ) {
    }

    /**
     * Simulation sans écriture : utile pour l'écran de confirmation (clavier ou voix).
     */
    public function preview(User $requester, array $data): array
    {
        Gate::forUser($requester)->authorize('create', Task::class);

        $p = $this->prepare($data);
        $assignee = User::findOrFail($p['assignee_id']);

        return [
            'assignment_allowed' => $this->hierarchy->canAssign($requester, $assignee),
            'requires_acceptance' => $requester->id !== $assignee->id,
            'planning' => $p['planning_mode'] === PlanningMode::FixedSlot
                ? $this->planning->check($assignee, $p['planned_start_at'], $p['planned_end_at'], null, $requester)->toArray()
                : null,
        ];
    }

    /**
     * Options (fixées par le serveur, jamais par le client) :
     * force, acknowledge_warnings, recurrence = ['rule_id' => int, 'occurrence_date' => 'Y-m-d'].
     */
    public function create(User $requester, array $data, array $options = []): Task
    {
        Gate::forUser($requester)->authorize('create', Task::class);

        $p = $this->prepare($data);
        $recurrence = $options['recurrence'] ?? null;

        return DB::transaction(function () use ($requester, $p, $options, $recurrence) {
            // Verrou sur l'exécutant : deux créations simultanées ne peuvent pas se chevaucher
            $assignee = User::whereKey($p['assignee_id'])->lockForUpdate()->firstOrFail();

            if (! $this->hierarchy->canAssign($requester, $assignee)) {
                throw BusinessRuleException::make(
                    'assignment_forbidden',
                    'Vous ne pouvez pas attribuer une tâche à un supérieur hiérarchique.',
                    [],
                    403,
                );
            }

            $forced = false;

            if ($p['planning_mode'] === PlanningMode::FixedSlot) {
                $forced = $this->planning
                    ->enforce($requester, $assignee, $p['planned_start_at'], $p['planned_end_at'], $options)['forced'];
            }

            $personal = $requester->id === $assignee->id;
            $source = $recurrence ? TaskSource::Recurrence : $p['source'];

            $task = Task::create([
                'title' => $p['title'],
                'description' => $p['description'],
                'requester_id' => $requester->id,
                'assignee_id' => $assignee->id,
                'category_id' => $p['category_id'],
                'location' => $p['location'],
                'client_reference' => $p['client_reference'],
                'planning_mode' => $p['planning_mode'],
                'planned_start_at' => $p['planned_start_at'],
                'planned_end_at' => $p['planned_end_at'],
                'estimated_minutes_requester' => $p['estimated_minutes_requester'],
                'due_at' => $p['due_at'],
                'original_due_at' => $p['due_at'],
                'priority' => $p['priority'],
                'is_priority' => $forced, // insertion forcée par un supérieur : la tâche passe en tête de liste
                'visibility' => $p['visibility'],
                'status' => $personal ? TaskStatus::Scheduled : TaskStatus::PendingAcceptance,
                'source' => $source,
                'event_id' => $p['event_id'],
                'recurrence_rule_id' => $recurrence['rule_id'] ?? null,
                'occurrence_date' => $recurrence['occurrence_date'] ?? null,
                'accepted_at' => $personal ? now() : null,
                'version' => 1,
            ]);

            TaskAssignment::create([
                'task_id' => $task->id,
                'user_id' => $assignee->id,
                'assigned_by' => $requester->id,
                'type' => 'initial',
                'status' => $personal ? RequestStatus::Accepted : RequestStatus::Pending,
                'responded_at' => $personal ? now() : null,
            ]);

            if ($p['visibility'] === TaskVisibility::Confidential) {
                $sharedIds = collect($p['shared_with'])
                    ->reject(fn ($id) => in_array($id, [$requester->id, $assignee->id], true))
                    ->unique();

                foreach ($sharedIds as $userId) {
                    TaskShare::create([
                        'task_id' => $task->id,
                        'user_id' => $userId,
                        'granted_by' => $requester->id,
                    ]);
                }
            }

            if ($p['voice_transcription_id']) {
                VoiceTranscription::where('id', $p['voice_transcription_id'])
                    ->where('user_id', $requester->id)
                    ->update([
                        'task_id' => $task->id,
                        'status' => VoiceStatus::Confirmed->value,
                        'final_text' => $p['voice_final_text'],
                        'confirmed_at' => now(),
                    ]);
            }

            $this->history->record($task, $requester, 'created', [], array_filter([
                'status' => $task->status->value,
                'assignee_id' => $assignee->id,
                'planning_mode' => $p['planning_mode']->value,
                'planned_start_at' => $p['planned_start_at']?->toIso8601String(),
                'planned_end_at' => $p['planned_end_at']?->toIso8601String(),
                'due_at' => $p['due_at']->toIso8601String(),
                'priority' => $p['priority']->value,
                'visibility' => $p['visibility']->value,
                'source' => $source->value,
                'recurrence_rule_id' => $recurrence['rule_id'] ?? null,
                'forced_insertion' => $forced ?: null,
            ], fn ($v) => $v !== null));

            DB::afterCommit(fn () => event(new TaskCreated($task)));

            return $task->load(['requester', 'assignee']);
        });
    }

    /** Valide et normalise les données (dates en UTC, enums). */
    private function prepare(array $data): array
    {
        $v = Validator::make($data, [
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'assignee_id' => ['required', 'integer', Rule::exists('users', 'id')->where('status', 'active')],
            'category_id' => ['nullable', 'integer', 'exists:task_categories,id'],
            'location' => ['nullable', 'string', 'max:255'],
            'client_reference' => ['nullable', 'string', 'max:255'],
            'planning_mode' => ['required', Rule::enum(PlanningMode::class)],
            'planned_start_at' => ['required_if:planning_mode,fixed_slot', 'nullable', 'date'],
            'planned_end_at' => ['nullable', 'date'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'due_at' => ['required_if:planning_mode,deadline', 'nullable', 'date'],
            'estimated_minutes_requester' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'priority' => ['nullable', Rule::enum(TaskPriority::class)],
            'visibility' => ['nullable', Rule::enum(TaskVisibility::class)],
            'source' => ['nullable', Rule::enum(TaskSource::class)],
            'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'shared_with' => ['nullable', 'array'],
            'shared_with.*' => ['integer', 'exists:users,id'],
            'voice_transcription_id' => ['nullable', 'integer', 'exists:voice_transcriptions,id'],
            'voice_final_text' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        $mode = PlanningMode::from($v['planning_mode']);
        $now = CarbonImmutable::now('UTC');
        $start = $end = null;
        $estimate = $v['estimated_minutes_requester'] ?? null;

        if ($mode === PlanningMode::FixedSlot) {
            $start = $this->planning->parse($v['planned_start_at']);

            $end = ! empty($v['planned_end_at'])
                ? $this->planning->parse($v['planned_end_at'])
                : (! empty($v['duration_minutes']) ? $start->addMinutes((int) $v['duration_minutes']) : null);

            if ($end === null) {
                throw ValidationException::withMessages(['planned_end_at' => 'Indiquez une heure de fin ou une durée.']);
            }
            if ($end <= $start) {
                throw ValidationException::withMessages(['planned_end_at' => 'La fin doit être après le début.']);
            }
            if ($start < $now->subMinutes(5)) {
                throw ValidationException::withMessages(['planned_start_at' => 'Le créneau ne peut pas commencer dans le passé.']);
            }

            $due = $end;
            $estimate ??= $this->planning->minutesBetween($start, $end);
        } else {
            $due = $this->planning->parse($v['due_at']);

            if ($due <= $now) {
                throw ValidationException::withMessages(['due_at' => 'L\'échéance doit être dans le futur.']);
            }
        }

        $voiceId = $v['voice_transcription_id'] ?? null;

        return [
            'title' => trim($v['title']),
            'description' => $v['description'] ?? null,
            'assignee_id' => (int) $v['assignee_id'],
            'category_id' => $v['category_id'] ?? null,
            'location' => $v['location'] ?? null,
            'client_reference' => $v['client_reference'] ?? null,
            'planning_mode' => $mode,
            'planned_start_at' => $start,
            'planned_end_at' => $end,
            'due_at' => $due,
            'estimated_minutes_requester' => $estimate,
            'priority' => TaskPriority::from($v['priority'] ?? 'normal'),
            'visibility' => TaskVisibility::from($v['visibility'] ?? 'normal'),
            'source' => $voiceId ? TaskSource::Voice : TaskSource::from($v['source'] ?? 'manual'),
            'event_id' => $v['event_id'] ?? null,
            'shared_with' => $v['shared_with'] ?? [],
            'voice_transcription_id' => $voiceId,
            'voice_final_text' => $v['voice_final_text'] ?? null,
        ];
    }
}