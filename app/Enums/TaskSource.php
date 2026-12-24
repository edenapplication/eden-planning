<?php

namespace App\Enums;

enum TaskSource: string
{
    case Manual = 'manual';
    case Voice = 'voice';
    case Recurrence = 'recurrence';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Saisie clavier',
            self::Voice => 'Dictée vocale',
            self::Recurrence => 'Récurrence',
        };
    }
}