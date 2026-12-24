<?php

namespace App\Events;

use App\Models\Task;
use App\Models\User;

class TaskActivity
{
    /**
     * @param  string  $action  transfer_requested, transfer_approved, transfer_rejected, transfer_cancelled,
     *                          extension_requested, extension_approved, extension_rejected, extension_cancelled,
     *                          evaluated, evaluation_edited, rework_requested, commented, shared, unshared, updated
     * @param  array   $data    identifiants utiles (request_id, comment_id...), jamais de contenu sensible
     */
    public function __construct(
        public Task $task,
        public string $action,
        public ?User $actor = null,
        public array $data = [],
    ) {
    }
}