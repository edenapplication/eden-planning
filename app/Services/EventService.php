<?php

namespace App\Services;

use App\Enums\EventResponse;
use App\Enums\EventStatus;
use App\Enums\NotificationType as T;
use App\Enums\TaskPriority;
use App\Enums\TaskVisibility;
use App\Exceptions\BusinessRuleException;
use App\Models\Event;
use App\Models\EventParticipant;
use App\Models\ScheduleException;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Événements : création, modification, annulation, réponses des participants.
 * Les conflits n'empêchent jamais un événement, mais ils demandent une confirmation explicite.
 */
class EventService
{
    public function __construct(
        private PlanningService $planning,
        private NotificationService $notifications,
        private AuditService $audit,
    ) {
    }

    // ---------------------------------------------------------------- Création

    public function create(User $actor, array $data, bool $acknowledge = false): Event
    {
        Gate::forUser($actor)->authorize('create', Event::class);

        $v = $this->validated($data, false);
        [$start, $end] = $this->range($v['starts_at'], $v['ends_at']);
        $this->assertFuture($start);

        $ids = $this->participantIds($actor, $v['participant_ids'] ?? []);
        $everyone = array_merge($ids, [$actor->id]);

        $this->assertAcknowledged($this->conflicts($start, $end, $everyone), $acknowledge);

        $event = DB::transaction(function () use ($actor, $v, $start, $end, $ids) {
            $event = Event::create([
                'organizer_id' => $actor->id,
                'title' => trim($v['title']),
                'description' => $this->clean($v['description'] ?? null),
                'starts_at' => $start,
                'ends_at' => $end,
                'location' => $this->clean($v['location'] ?? null),
                'priority' => TaskPriority::from($v['priority'] ?? 'normal'),
                'visibility' => TaskVisibility::from($v['visibility'] ?? 'normal'),
                'status' => EventStatus::Scheduled,
            ]);

            EventParticipant::create([
                'event_id' => $event->id,
                'user_id' => $actor->id,
                'response' => EventResponse::Accepted,
                'responded_at' => now(),
            ]);

            foreach ($ids as $id) {
                EventParticipant::create(['event_id' => $event->id, 'user_id' => $id, 'response' => EventResponse::Pending]);
            }

            return $event;
        });

        $this->audit->log('event.created', $event, ['participants' => count($ids)], $actor);
        $this->invite($event, $actor, $ids);
        $this->notifyImpact($event, $actor, $start, $end, $everyone);

        return $event->load(['organizer', 'participants.user']);
    }

    // ---------------------------------------------------------------- Modification

    public function update(User $actor, Event $event, array $data, bool $acknowledge = false): Event
    {
        $v = $this->validated($data, true);

        [$e, $info] = DB::transaction(function () use ($actor, $event, $v, $acknowledge) {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('update', $e);

            if ($e->ends_at <= now()) {
                throw BusinessRuleException::make('event_over', 'Cet événement est terminé.', [], 409);
            }

            $oldStart = CarbonImmutable::instance($e->starts_at);
            $oldEnd = CarbonImmutable::instance($e->ends_at);

            [$start, $end] = $this->range(
                $v['starts_at'] ?? $oldStart->toIso8601String(),
                $v['ends_at'] ?? $oldEnd->toIso8601String(),
            );

            $timeChanged = ! $start->equalTo($oldStart) || ! $end->equalTo($oldEnd);

            if ($timeChanged) {
                if ($oldStart <= now()) {
                    throw BusinessRuleException::make('event_started', 'L\'événement a déjà commencé : son horaire ne peut plus être modifié.', [], 409);
                }

                $this->assertFuture($start);
            }

            $current = EventParticipant::where('event_id', $e->id)
                ->where('user_id', '!=', $e->organizer_id)
                ->pluck('user_id')->map(fn ($i) => (int) $i)->all();

            $wanted = array_key_exists('participant_ids', $v)
                ? $this->participantIds($actor, $v['participant_ids'] ?? [])
                : $current;

            $added = array_values(array_diff($wanted, $current));
            $removed = array_values(array_diff($current, $wanted));
            $kept = array_values(array_intersect($current, $wanted));

            $attrs = [];
            $changed = [];

            foreach (['title', 'description', 'location'] as $key) {
                if (! array_key_exists($key, $v)) {
                    continue;
                }

                $value = $this->clean($v[$key]);

                if ($value !== $e->{$key}) {
                    $attrs[$key] = $value;
                    $changed[] = $key;
                }
            }

            foreach (['priority' => TaskPriority::class, 'visibility' => TaskVisibility::class] as $key => $enum) {
                if (array_key_exists($key, $v) && $v[$key] !== $e->{$key}->value) {
                    $attrs[$key] = $enum::from($v[$key]);
                    $changed[] = $key;
                }
            }

            if ($timeChanged) {
                $attrs['starts_at'] = $start;
                $attrs['ends_at'] = $end;
                $changed[] = 'time';
            }

            if ($attrs === [] && $added === [] && $removed === []) {
                return [$e, null]; // rien n'a changé
            }

            $check = $timeChanged ? array_merge($kept, $added, [$e->organizer_id]) : $added;

            $this->assertAcknowledged($this->conflicts($start, $end, $check, $e->id), $acknowledge);

            if ($attrs) {
                $e->update($attrs);
            }

            if ($removed) {
                EventParticipant::where('event_id', $e->id)->whereIn('user_id', $removed)->delete();
            }

            foreach ($added as $id) {
                EventParticipant::create(['event_id' => $e->id, 'user_id' => $id, 'response' => EventResponse::Pending]);
            }

            // Nouvel horaire : tout le monde doit confirmer de nouveau
            if ($timeChanged && $kept) {
                EventParticipant::where('event_id', $e->id)->whereIn('user_id', $kept)->update([
                    'response' => EventResponse::Pending->value,
                    'decline_reason' => null,
                    'responded_at' => null,
                ]);
            }

            return [$e->fresh(), compact('changed', 'timeChanged', 'added', 'removed', 'kept', 'start', 'end', 'check')];
        });

        if ($info === null) {
            return $e->load(['organizer', 'participants.user']);
        }

        $this->audit->log('event.updated', $e, [
            'fields' => $info['changed'],
            'added' => count($info['added']),
            'removed' => count($info['removed']),
        ], $actor);

        if ($info['added']) {
            $this->invite($e, $actor, $info['added']);
        }

        $material = $info['timeChanged'] || array_intersect($info['changed'], ['title', 'description', 'location']);

        if ($material) {
            $body = $info['timeChanged']
                ? "« {$e->title} » est déplacé : {$this->notifications->when($info['start'])}. Merci de confirmer votre présence."
                : "« {$e->title} » a été modifié par {$actor->full_name}.";

            foreach ($info['kept'] as $userId) {
                $this->notifications->notify($userId, T::EventUpdated, 'Événement modifié', $body, null, ['event_id' => $e->id], null, false, $e);
            }
        }

        foreach ($info['removed'] as $userId) {
            $this->notifications->notify($userId, T::EventUpdated, 'Événement modifié', "Vous ne participez plus à « {$e->title} ».", null, [], null, false, $e);
        }

        if ($info['timeChanged'] || $info['added']) {
            $this->notifyImpact($e, $actor, $info['start'], $info['end'], $info['check']);
        }

        return $e->load(['organizer', 'participants.user']);
    }

    // ---------------------------------------------------------------- Annulation

    public function cancel(User $actor, Event $event, string $reason): Event
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Un motif est obligatoire.']);
        }

        $e = DB::transaction(function () use ($actor, $event, $reason) {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('cancel', $e);

            if ($e->ends_at <= now()) {
                throw BusinessRuleException::make('event_over', 'Cet événement est terminé.', [], 409);
            }

            $e->update([
                'status' => EventStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            return $e;
        });

        $this->audit->log('event.cancelled', $e, [], $actor);

        $participants = EventParticipant::where('event_id', $e->id)->where('user_id', '!=', $actor->id)->pluck('user_id');

        foreach ($participants as $userId) {
            $this->notifications->notify(
                $userId,
                T::EventCancelled,
                'Événement annulé',
                "{$actor->full_name} a annulé « {$e->title} » ({$this->notifications->when($e->starts_at)}). Motif : {$reason}",
                null,
                ['event_id' => $e->id],
                "event_cancelled:{$e->id}:{$userId}",
                false,
                $e,
            );
        }

        return $e->load(['organizer', 'participants.user']);
    }

    // ---------------------------------------------------------------- Réponse d'un participant

    public function respond(User $actor, Event $event, bool $accept, ?string $reason = null): EventParticipant
    {
        $reason = trim((string) $reason);

        if (! $accept && mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Un motif est obligatoire pour décliner.']);
        }

        [$participant, $e] = DB::transaction(function () use ($actor, $event, $accept, $reason) {
            $e = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();

            Gate::forUser($actor)->authorize('respond', $e);

            if ($e->organizer_id === $actor->id) {
                throw BusinessRuleException::make('organizer', 'Vous organisez cet événement : annulez-le plutôt que de le décliner.');
            }

            if ($e->starts_at <= now()) {
                throw BusinessRuleException::make('event_started', 'L\'événement a déjà commencé.', [], 409);
            }

            $p = EventParticipant::where('event_id', $e->id)->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();

            $p->update([
                'response' => $accept ? EventResponse::Accepted : EventResponse::Declined,
                'decline_reason' => $accept ? null : $reason,
                'responded_at' => now(),
            ]);

            return [$p, $e];
        });

        $this->notifications->notify(
            $e->organizer_id,
            T::EventResponded,
            'Réponse à un événement',
            $accept
                ? "{$actor->full_name} participera à « {$e->title} »."
                : "{$actor->full_name} ne participera pas à « {$e->title} ». Motif : {$reason}",
            null,
            ['event_id' => $e->id],
            "event_response:{$participant->id}:" . ($participant->responded_at?->getTimestamp() ?? 0),
            false,
            $e,
        );

        return $participant;
    }

    // ---------------------------------------------------------------- Conflits

    /**
     * Conflits par participant : tâches à créneau fixe, autres événements, absences.
     * Aucun titre n'est renvoyé : seulement des horaires.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, array{user: array, tasks: array, events: array, absences: array}>
     */
    public function conflicts(CarbonImmutable $start, CarbonImmutable $end, array $userIds, ?int $ignoreEventId = null): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if ($userIds === []) {
            return [];
        }

        $report = [];

        foreach ($this->overlappingTasks($start, $end, $userIds) as $task) {
            $report[$task->assignee_id]['tasks'][] = ['starts_at' => $this->iso($task->planned_start_at), 'ends_at' => $this->iso($task->planned_end_at)];
        }

        $others = EventParticipant::whereIn('user_id', $userIds)
            ->where('response', '!=', EventResponse::Declined->value)
            ->whereHas('event', fn ($q) => $q
                ->where('status', EventStatus::Scheduled->value)
                ->where('starts_at', '<', $end)
                ->where('ends_at', '>', $start)
                ->when($ignoreEventId, fn ($q2) => $q2->where('id', '!=', $ignoreEventId)))
            ->with('event:id,starts_at,ends_at')
            ->get();

        foreach ($others as $p) {
            $report[$p->user_id]['events'][] = ['starts_at' => $this->iso($p->event->starts_at), 'ends_at' => $this->iso($p->event->ends_at)];
        }

        $absences = ScheduleException::whereIn('user_id', $userIds)->where('starts_at', '<', $end)->where('ends_at', '>', $start)->get();

        foreach ($absences as $a) {
            $report[$a->user_id]['absences'][] = [
                'label' => $a->type->label(),
                'starts_at' => $this->iso($a->starts_at),
                'ends_at' => $this->iso($a->ends_at),
            ];
        }

        if ($report === []) {
            return [];
        }

        $users = User::whereIn('id', array_keys($report))->get()->keyBy('id');

        return collect($report)->map(fn ($row, $userId) => [
            'user' => ['id' => (int) $userId, 'name' => $users[$userId]->full_name],
            'tasks' => $row['tasks'] ?? [],
            'events' => $row['events'] ?? [],
            'absences' => $row['absences'] ?? [],
        ])->values()->all();
    }

    private function assertAcknowledged(array $conflicts, bool $acknowledge): void
    {
        if ($conflicts !== [] && ! $acknowledge) {
            throw BusinessRuleException::make(
                'event_conflicts',
                'Des participants ont déjà des tâches, des événements ou des absences sur ce créneau.',
                ['conflicts' => $conflicts],
            );
        }
    }

    private function overlappingTasks(CarbonImmutable $start, CarbonImmutable $end, array $userIds)
    {
        return Task::query()
            ->whereIn('assignee_id', $userIds)
            ->occupyingPlanning()
            ->where('planning_mode', 'fixed_slot')
            ->where('planned_start_at', '<', $end)
            ->where('planned_end_at', '>', $start)
            ->with(['requester', 'assignee'])
            ->get();
    }

    // ---------------------------------------------------------------- Notifications

    /** @param array<int, int> $userIds */
    private function invite(Event $event, User $actor, array $userIds): void
    {
        $rows = EventParticipant::where('event_id', $event->id)->whereIn('user_id', $userIds)->get();
        $where = $event->location ? " ({$event->location})" : '';

        foreach ($rows as $row) {
            $this->notifications->notify(
                $row->user_id,
                T::EventInvited,
                'Invitation à un événement',
                "{$actor->full_name} vous invite à « {$event->title} » — {$this->notifications->when($event->starts_at)}{$where}. Merci de répondre.",
                null,
                ['event_id' => $event->id],
                'event_invited:' . $row->id,
                false,
                $event,
            );
        }
    }

    /** Prévient les demandeurs des tâches qui chevauchent l'événement ; rien n'est déplacé. */
    private function notifyImpact(Event $event, User $actor, CarbonImmutable $start, CarbonImmutable $end, array $userIds): void
    {
        $what = $event->visibility === TaskVisibility::Confidential
            ? 'Un événement confidentiel'
            : "L'événement « {$event->title} »";

        foreach ($this->overlappingTasks($start, $end, $userIds) as $task) {
            if ($task->requester_id === $task->assignee_id || $task->requester_id === $actor->id) {
                continue;
            }

            $this->notifications->notify(
                $task->requester,
                T::ScheduleImpact,
                'Planning impacté',
                "{$what} ({$this->notifications->when($start)}) chevauche {$this->notifications->taskLabel($task)} confiée à {$task->assignee->full_name}. Replanifiez ou réattribuez la tâche.",
                $task,
                [],
                "event_impact:{$event->id}:{$task->id}:{$start->getTimestamp()}",
            );
        }
    }

    // ---------------------------------------------------------------- Utilitaires

    private function validated(array $data, bool $partial): array
    {
        $sometimes = $partial ? ['sometimes'] : [];

        return Validator::make($data, [
            'title' => [...$sometimes, 'required', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'starts_at' => [...$sometimes, 'required', 'date'],
            'ends_at' => [...$sometimes, 'required', 'date'],
            'priority' => ['sometimes', Rule::enum(TaskPriority::class)],
            'visibility' => ['sometimes', Rule::enum(TaskVisibility::class)],
            'participant_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'participant_ids.*' => ['integer', Rule::exists('users', 'id')->where('status', 'active')],
        ])->validate();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(string $startsAt, string $endsAt): array
    {
        $start = $this->planning->parse($startsAt);
        $end = $this->planning->parse($endsAt);

        if ($end <= $start) {
            throw ValidationException::withMessages(['ends_at' => 'La fin doit être après le début.']);
        }

        if ($end->getTimestamp() - $start->getTimestamp() > 7 * 86400) {
            throw ValidationException::withMessages(['ends_at' => 'Un événement ne peut pas durer plus de 7 jours.']);
        }

        return [$start, $end];
    }

    private function assertFuture(CarbonImmutable $start): void
    {
        if ($start < CarbonImmutable::now('UTC')->subMinutes(5)) {
            throw ValidationException::withMessages(['starts_at' => 'L\'événement ne peut pas commencer dans le passé.']);
        }
    }

    /** @return array<int, int> */
    private function participantIds(User $actor, array $ids): array
    {
        return collect($ids)->map(fn ($id) => (int) $id)->unique()->reject(fn ($id) => $id === $actor->id)->values()->all();
    }

    private function clean(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function iso(CarbonInterface $date): string
    {
        return CarbonImmutable::instance($date)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}