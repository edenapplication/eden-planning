<?php

namespace App\Console\Commands;

use App\Services\ReminderService;
use Illuminate\Console\Command;

class TasksRemind extends Command
{
    protected $signature = 'tasks:remind';

    protected $description = 'Envoie les rappels de début, de fin, d\'acceptation, de retard et d\'évaluation.';

    public function handle(ReminderService $reminders): int
    {
        $this->info(json_encode($reminders->run()));

        return self::SUCCESS;
    }
}