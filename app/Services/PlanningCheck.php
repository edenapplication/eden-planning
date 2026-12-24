<?php

namespace App\Services;

final class PlanningCheck
{
    public function __construct(
        public array $taskConflicts = [],
        public array $eventConflicts = [],
        public array $absences = [],
        public array $warnings = [],
    ) {
    }

    public function hasConflicts(): bool
    {
        return $this->taskConflicts !== [] || $this->eventConflicts !== [];
    }

    public function toArray(): array
    {
        return [
            'task_conflicts' => $this->taskConflicts,
            'event_conflicts' => $this->eventConflicts,
            'absences' => $this->absences,
            'warnings' => $this->warnings,
        ];
    }
}