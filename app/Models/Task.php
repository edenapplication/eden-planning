<?php

namespace App\Models;

use App\Enums\PlanningMode;
use App\Enums\TaskPriority;
use App\Enums\TaskSource;
use App\Enums\TaskStatus;
use App\Enums\TaskVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Task extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'planning_mode' => PlanningMode::class,
            'priority' => TaskPriority::class,
            'visibility' => TaskVisibility::class,
            'status' => TaskStatus::class,
            'source' => TaskSource::class,
            'planned_start_at' => 'datetime',
            'planned_end_at' => 'datetime',
            'due_at' => 'datetime',
            'original_due_at' => 'datetime',
            'accepted_at' => 'datetime',
            'actual_start_at' => 'datetime',
            'actual_end_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'occurrence_date' => 'date',
            'version' => 'integer',
        ];
    }

    public function scopeOccupyingPlanning(Builder $query): Builder
    {
        return $query->whereIn(
            'status',
            array_map(fn (TaskStatus $s) => $s->value, TaskStatus::occupyingPlanning())
        );
    }

    public function scopeForAssignee(Builder $query, User|int $user): Builder
    {
        return $query->where('assignee_id', $user instanceof User ? $user->id : $user);
    }

    public function isPersonal(): bool
    {
        return $this->requester_id === $this->assignee_id;
    }

    public function isConfidential(): bool
    {
        return $this->visibility === TaskVisibility::Confidential;
    }

    public function openPause(): ?TaskPause
    {
        return $this->pauses()->whereNull('ended_at')->latest('started_at')->first();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TaskCategory::class, 'category_id');
    }

    public function recurrenceRule(): BelongsTo
    {
        return $this->belongsTo(TaskRecurrenceRule::class, 'recurrence_rule_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(TaskAssignment::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(TaskHistory::class);
    }

    public function transferRequests(): HasMany
    {
        return $this->hasMany(TaskTransferRequest::class);
    }

    public function extensionRequests(): HasMany
    {
        return $this->hasMany(TaskExtensionRequest::class);
    }

    public function pauses(): HasMany
    {
        return $this->hasMany(TaskPause::class);
    }

    public function evaluation(): HasOne
    {
        return $this->hasOne(TaskEvaluation::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TaskComment::class);
    }

    public function shares(): HasMany
    {
        return $this->hasMany(TaskShare::class);
    }
}