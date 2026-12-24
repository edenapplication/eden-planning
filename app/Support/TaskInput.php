<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** Seuls ces champs sont acceptés depuis le client à la création d'une tâche. */
final class TaskInput
{
    public const FIELDS = [
        'title', 'description', 'assignee_id', 'category_id', 'location', 'client_reference',
        'planning_mode', 'planned_start_at', 'planned_end_at', 'duration_minutes', 'due_at',
        'estimated_minutes_requester', 'priority', 'visibility', 'shared_with',
    ];

    public const EDITABLE = [
        'title', 'description', 'priority', 'location', 'client_reference', 'category_id',
        'planned_start_at', 'planned_end_at', 'duration_minutes', 'due_at',
    ];

    public static function from(Request $request): array
    {
        return Arr::only((array) $request->input(), self::FIELDS);
    }

    public static function editable(Request $request): array
    {
        return Arr::only((array) $request->input(), self::EDITABLE);
    }
}