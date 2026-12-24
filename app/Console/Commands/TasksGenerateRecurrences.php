<?php

namespace App\Console\Commands;

use App\Models\TaskRecurrenceRule;
use App\Services\RecurrenceService;
use Illuminate\Console\Command;

class TasksGenerateRecurrences extends Command
{
    protected $signature = 'tasks:generate-recurrences';

    protected $description = 'Prolonge les occurrences des récurrences actives jusqu\'à l\'horizon.';

    public function handle(RecurrenceService $service): int
    {
        $created = 0;

        TaskRecurrenceRule::where('status', 'active')
            ->with(['requester', 'assignee'])
            ->orderBy('id')
            ->each(function (TaskRecurrenceRule $rule) use ($service, &$created) {
                try {
                    $created += $service->generate($rule)['created'];
                } catch (\Throwable $e) {
                    report($e); // une règle en erreur ne bloque pas les autres
                }
            });

        $this->info("Occurrences créées : {$created}");

        return self::SUCCESS;
    }
}