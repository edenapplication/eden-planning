<?php

namespace App\Console\Commands;

use App\Services\ReportScheduleService;
use Illuminate\Console\Command;

class ReportsRunSchedules extends Command
{
    protected $signature = 'reports:run-schedules';

    protected $description = 'Génère les rapports mensuels automatiques arrivés à échéance.';

    public function handle(ReportScheduleService $schedules): int
    {
        $this->info(json_encode($schedules->runDue()));

        return self::SUCCESS;
    }
}