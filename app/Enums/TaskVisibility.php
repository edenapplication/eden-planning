<?php

namespace App\Enums;

enum TaskVisibility: string
{
    case Normal = 'normal';
    case Confidential = 'confidential';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normale',
            self::Confidential => 'Confidentielle',
        };
    }
}