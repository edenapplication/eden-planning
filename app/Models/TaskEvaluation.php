<?php

namespace App\Models;

use App\Enums\Appreciation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskEvaluation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'rating' => Appreciation::class,
            'evaluated_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    public function canBeEdited(): bool
    {
        $hours = (int) Setting::get('evaluation_edit_hours', 24);

        return $this->evaluated_at->copy()->addHours($hours)->isFuture();
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluator_id');
    }
}