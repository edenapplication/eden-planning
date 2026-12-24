<?php

namespace App\Events;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;

class TaskTransitioned
{
    public function __construct(
        public Task $task,
        public TaskStatus $from,
        public TaskStatus $to,
        public ?User $actor,
        public string $action,
    ) {
    }
}