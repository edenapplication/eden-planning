<?php

namespace App\Enums;

enum NotificationType: string
{
    case Test = 'test';
    case TaskAssigned = 'task_assigned';
    case ReacceptanceRequired = 'reacceptance_required';
    case TaskAccepted = 'task_accepted';
    case TaskRejected = 'task_rejected';
    case TaskStarted = 'task_started';
    case TaskAutoStarted = 'task_auto_started';
    case TaskStartSoon = 'task_start_soon';
    case TaskEndingSoon = 'task_ending_soon';
    case TaskOverdue = 'task_overdue';
    case TaskPaused = 'task_paused';
    case TaskResumed = 'task_resumed';
    case TaskCompleted = 'task_completed';
    case TaskSuspended = 'task_suspended';
    case SuspensionLifted = 'suspension_lifted';
    case TaskCancelled = 'task_cancelled';
    case TaskExpired = 'task_expired';
    case TaskRework = 'task_rework';
    case TaskUpdated = 'task_updated';
    case TransferRequested = 'transfer_requested';
    case TransferApproved = 'transfer_approved';
    case TransferRejected = 'transfer_rejected';
    case TransferCancelled = 'transfer_cancelled';
    case ExtensionRequested = 'extension_requested';
    case ExtensionApproved = 'extension_approved';
    case ExtensionRejected = 'extension_rejected';
    case ExtensionCancelled = 'extension_cancelled';
    case TaskEvaluated = 'task_evaluated';
    case TaskCommented = 'task_commented';
    case TaskShared = 'task_shared';
    case AcceptanceReminder = 'acceptance_reminder';
    case AcceptanceUrgent = 'acceptance_urgent';
    case EvaluationReminder = 'evaluation_reminder';
    case ScheduleImpact = 'schedule_impact';
    case EventInvited = 'event_invited';
    case EventUpdated = 'event_updated';
    case EventCancelled = 'event_cancelled';
    case EventResponded = 'event_responded';
    case EventReminder = 'event_reminder';
    case ReportReady = 'report_ready';

    public function label(): string
    {
        return match ($this) {
            self::Test => 'Test',
            self::TaskAssigned => 'Nouvelle tâche',
            self::ReacceptanceRequired => 'Nouvelle acceptation requise',
            self::TaskAccepted => 'Tâche acceptée',
            self::TaskRejected => 'Tâche refusée',
            self::TaskStarted => 'Tâche démarrée',
            self::TaskAutoStarted => 'Démarrage automatique',
            self::TaskStartSoon => 'Début imminent',
            self::TaskEndingSoon => 'Fin imminente',
            self::TaskOverdue => 'Tâche en retard',
            self::TaskPaused => 'Tâche en pause',
            self::TaskResumed => 'Tâche reprise',
            self::TaskCompleted => 'Tâche terminée',
            self::TaskSuspended => 'Tâche suspendue',
            self::SuspensionLifted => 'Suspension levée',
            self::TaskCancelled => 'Tâche annulée',
            self::TaskExpired => 'Tâche expirée',
            self::TaskRework => 'Tâche à refaire',
            self::TaskUpdated => 'Tâche modifiée',
            self::TransferRequested => 'Demande de transfert',
            self::TransferApproved => 'Transfert accepté',
            self::TransferRejected => 'Transfert refusé',
            self::TransferCancelled => 'Demande de transfert retirée',
            self::ExtensionRequested => 'Demande de prolongation',
            self::ExtensionApproved => 'Prolongation accordée',
            self::ExtensionRejected => 'Prolongation refusée',
            self::ExtensionCancelled => 'Demande de prolongation retirée',
            self::TaskEvaluated => 'Tâche évaluée',
            self::TaskCommented => 'Nouveau commentaire',
            self::TaskShared => 'Tâche partagée',
            self::AcceptanceReminder => 'Rappel d\'acceptation',
            self::AcceptanceUrgent => 'Acceptation urgente',
            self::EvaluationReminder => 'Rappel d\'évaluation',
            self::ScheduleImpact => 'Planning impacté',
            self::EventInvited => 'Invitation à un événement',
            self::EventUpdated => 'Événement modifié',
            self::EventCancelled => 'Événement annulé',
            self::EventResponded => 'Réponse à un événement',
            self::EventReminder => 'Rappel d\'événement',
            self::ReportReady => 'Rapport prêt',
        };
    }

    /** Types informatifs que l'utilisateur peut désactiver. Les autres sont toujours actifs. */
    public function mutable(): bool
    {
        return in_array($this, self::mutableCases(), true);
    }

    /** @return array<int, self> */
    public static function mutableCases(): array
    {
        return [
            self::TaskAccepted, self::TaskStarted, self::TaskPaused, self::TaskResumed,
            self::TaskCommented, self::TaskShared, self::TaskUpdated,
            self::TransferCancelled, self::ExtensionCancelled, self::EventResponded,
        ];
    }

    /** Alertes horaires : son et vibration insistants, notification qui reste affichée. */
    public function alarm(): bool
    {
        return in_array($this, [self::TaskAutoStarted, self::TaskStartSoon, self::TaskEndingSoon, self::EventReminder], true);
    }

    /** Texte générique sur l'écran verrouillé. */
    public function sensitiveByDefault(): bool
    {
        return in_array($this, [self::TaskEvaluated, self::EvaluationReminder], true);
    }
}