<?php

namespace App\Console\Commands;

use App\Services\TaskLifecycleService;
use Illuminate\Console\Command;

class TasksTick extends Command
{
    protected $signature = 'tasks:tick';

    protected $description = 'Expire les tâches non acceptées et démarre automatiquement les tâches planifiées.';

    public function handle(TaskLifecycleService $lifecycle): int
    {
        $expired = $lifecycle->expireOverdue();
        $started = $lifecycle->autoStartDue();

        $this->info("Expirées : {$expired} | Démarrées : {$started}");

        return self::SUCCESS;
    }
}