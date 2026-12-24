<?php

namespace App\Enums;

enum VoiceStatus: string
{
    case Pending = 'pending';
    case Transcribed = 'transcribed';
    case Extracted = 'extracted';
    case Confirmed = 'confirmed';
    case Discarded = 'discarded';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En attente',
            self::Transcribed => 'Transcrite',
            self::Extracted => 'Champs extraits',
            self::Confirmed => 'Confirmée',
            self::Discarded => 'Abandonnée',
            self::Failed => 'Échec',
        };
    }
}