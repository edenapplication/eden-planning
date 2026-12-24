<?php

namespace App\Enums;

enum Appreciation: string
{
    case Excellent = 'excellent';
    case Good = 'good';
    case FairlyGood = 'fairly_good';
    case Average = 'average';
    case Insufficient = 'insufficient';

    public function label(): string
    {
        return match ($this) {
            self::Excellent => 'Excellent',
            self::Good => 'Bien',
            self::FairlyGood => 'Assez bien',
            self::Average => 'Moyen',
            self::Insufficient => 'Insuffisant',
        };
    }

    /** Pour les statistiques uniquement ; jamais attribué automatiquement. */
    public function score(): int
    {
        return match ($this) {
            self::Excellent => 5,
            self::Good => 4,
            self::FairlyGood => 3,
            self::Average => 2,
            self::Insufficient => 1,
        };
    }
}