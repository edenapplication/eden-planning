<?php

namespace App\Enums;

enum TaskStatus: string
{
    case PendingAcceptance = 'pending_acceptance';
    case Rejected = 'rejected';
    case Scheduled = 'scheduled';
    case InProgress = 'in_progress';
    case Paused = 'paused';
    case Suspended = 'suspended';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::PendingAcceptance => 'En attente d\'acceptation',
            self::Rejected => 'Refusée',
            self::Scheduled => 'Planifiée',
            self::InProgress => 'En cours',
            self::Paused => 'En pause',
            self::Suspended => 'Suspendue',
            self::Completed => 'Terminée',
            self::Cancelled => 'Annulée',
            self::Expired => 'Expirée',
        };
    }

    /** @return array<int, self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PendingAcceptance => [self::Scheduled, self::Rejected, self::Cancelled, self::Expired],
            self::Rejected => [self::PendingAcceptance, self::Cancelled],
            self::Scheduled => [self::InProgress, self::PendingAcceptance, self::Suspended, self::Cancelled],
            self::InProgress => [self::Paused, self::Suspended, self::Completed, self::Cancelled],
            self::Paused => [self::InProgress, self::PendingAcceptance, self::Cancelled], // transfert d'une tâche commencée
            self::Suspended => [self::Scheduled, self::InProgress, self::Cancelled],
            self::Completed => [self::InProgress, self::Scheduled], // « à refaire »
            self::Expired => [self::PendingAcceptance, self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled], true);
    }

    public function occupiesPlanning(): bool
    {
        return in_array($this, self::occupyingPlanning(), true);
    }

    /** @return array<int, self> */
    public static function occupyingPlanning(): array
    {
        return [self::PendingAcceptance, self::Scheduled, self::InProgress, self::Paused];
    }
}