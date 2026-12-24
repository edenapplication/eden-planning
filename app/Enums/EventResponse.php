<?php

namespace App\Enums;

enum EventResponse: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Sans réponse',
            self::Accepted => 'Accepté',
            self::Declined => 'Décliné',
        };
    }
}