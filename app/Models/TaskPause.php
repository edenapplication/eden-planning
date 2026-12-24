<?php

namespace App\Models;

use App\Enums\PauseType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskPause extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => PauseType::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function ender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }
}