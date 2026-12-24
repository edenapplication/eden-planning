<?php

namespace App\Console\Commands;

use App\Services\EventReminderService;
use Illuminate\Console\Command;

class EventsRemind extends Command
{
    protected $signature = 'events:remind';

    protected $description = 'Envoie les rappels de début des événements.';

    public function handle(EventReminderService $reminders): int
    {
        $this->info((string) $reminders->run());

        return self::SUCCESS;
    }
}