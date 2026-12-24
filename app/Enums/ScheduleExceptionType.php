<?php

namespace App\Enums;

enum ScheduleExceptionType: string
{
    case Leave = 'leave';
    case Absence = 'absence';
    case Rest = 'rest';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Leave => 'Congé',
            self::Absence => 'Absence',
            self::Rest => 'Repos',
            self::Other => 'Autre',
        };
    }
}