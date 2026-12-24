<?php

namespace App\Enums;

enum RecurrenceFrequency: string
{
    case Daily = 'daily';
    case SelectedWeekdays = 'selected_weekdays';
    case Weekly = 'weekly';
    case Biweekly = 'biweekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::Daily => 'Quotidienne',
            self::SelectedWeekdays => 'Jours de la semaine choisis',
            self::Weekly => 'Hebdomadaire',
            self::Biweekly => 'Toutes les deux semaines',
            self::Monthly => 'Mensuelle',
            self::Quarterly => 'Trimestrielle',
            self::Yearly => 'Annuelle',
            self::Custom => 'Personnalisée',
        };
    }
}