<?php

namespace App\Enums;

enum PlanningMode: string
{
    case FixedSlot = 'fixed_slot';
    case Deadline = 'deadline';

    public function label(): string
    {
        return match ($this) {
            self::FixedSlot => 'Créneau fixe',
            self::Deadline => 'Échéance',
        };
    }
}