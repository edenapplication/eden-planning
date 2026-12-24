<?php

namespace App\Enums;

enum PauseType: string
{
    case Pause = 'pause';           // décidée par l'exécutant
    case Suspension = 'suspension'; // décidée par le demandeur

    public function label(): string
    {
        return match ($this) {
            self::Pause => 'Pause',
            self::Suspension => 'Suspension',
        };
    }
}