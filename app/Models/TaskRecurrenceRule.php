<?php

namespace App\Models;

use App\Enums\RecurrenceFrequency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskRecurrenceRule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'template' => 'array',
            'frequency' => RecurrenceFrequency::class,
            'weekdays' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'generated_until' => 'date',
            'skip_non_working_days' => 'boolean',
            'interval_value' => 'integer',
            'duration_minutes' => 'integer',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'recurrence_rule_id');
    }
}