<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\PushSubscription;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class PushService
{
    public function isConfigured(): bool
    {
        return filled(config('push.vapid.public_key')) && filled(config('push.vapid.private_key'));
    }

    /** Envoie la notification à tous les appareils de l'utilisateur. Retourne le nombre d'envois réussis. */
    public function send(UserNotification $notification): int
    {
        if (! $this->isConfigured()) {
            Log::warning('Push non configuré : clés VAPID absentes.');

            return 0;
        }

        $subscriptions = PushSubscription::where('user_id', $notification->user_id)->get();

        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $webPush = new WebPush(['VAPID' => [
            'subject' => config('push.vapid.subject'),
            'publicKey' => config('push.vapid.public_key'),
            'privateKey' => config('push.vapid.private_key'),
        ]]);

        $type = $this->type($notification);
        $payload = json_encode($this->payload($notification), JSON_UNESCAPED_UNICODE);

        // Priorité haute : livraison immédiate même quand le téléphone est au repos.
        // Les alertes horaires périmées vite (15 min) ne valent plus rien si elles arrivent en retard.
        $options = [
            'TTL' => $type?->alarm() ? 900 : 86400,
            'urgency' => $this->important($type) ? 'high' : 'normal',
        ];

        $sent = 0;

        foreach ($subscriptions as $subscription) {
            $report = $webPush->sendOneNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'contentEncoding' => $subscription->content_encoding ?: 'aes128gcm',
                    'keys' => ['p256dh' => $subscription->p256dh_key, 'auth' => $subscription->auth_token],
                ]),
                $payload,
                $options,
            );

            if ($report->isSuccess()) {
                $sent++;
                $subscription->update(['last_used_at' => now()]);
            } elseif ($report->isSubscriptionExpired()) {
                $subscription->delete(); // appareil désinscrit : on nettoie
            } else {
                Log::info('Push refusé : ' . $report->getReason());
            }
        }

        if ($sent > 0) {
            $notification->update(['sent_at' => now()]);
        }

        return $sent;
    }

    /**
     * Contenu envoyé au téléphone. Les alertes sensibles restent génériques sur l'écran verrouillé.
     * « group » regroupe les alertes d'une même tâche, d'un même événement ou d'un même rapport en une seule notification.
     */
    public function payload(UserNotification $notification): array
    {
        $notification->loadMissing(['task:id,title', 'event:id,title']);

        $type = $this->type($notification);
        $data = (array) ($notification->data ?? []);
        $sensitive = (bool) $notification->is_sensitive;

        $taskId = $notification->task_id;
        $eventId = $notification->event_id;
        $reportId = ! empty($data['report_id']) ? (int) $data['report_id'] : null;

        [$route, $url] = match (true) {
            $taskId !== null => ["#/tache/{$taskId}", "/?tache={$taskId}"],
            $eventId !== null => ["#/evenement/{$eventId}", "/?evenement={$eventId}"],
            $reportId !== null => ["#/rapport/{$reportId}", "/?rapport={$reportId}"],
            default => ['#/notifications', '/notifications'],
        };

        $group = match (true) {
            $sensitive => 'private',
            $taskId !== null => "task-{$taskId}",
            $eventId !== null => "event-{$eventId}",
            $reportId !== null => "report-{$reportId}",
            default => 'n-' . $notification->id,
        };

        return [
            'title' => $sensitive ? 'EDEN Planning' : $notification->title,
            'body' => $sensitive ? 'Vous avez une nouvelle notification.' : (string) $notification->body,
            'generic' => $sensitive,
            'group' => $group,
            'group_title' => $sensitive ? null : ($notification->task?->title ?? $notification->event?->title),
            'route' => $route,
            'url' => $url,
            'notification_id' => $notification->id,
            // Lien signé et temporaire : « Marquer comme lu » fonctionne sans ouvrir l'application
            'read_url' => Route::has('push.read')
                ? URL::temporarySignedRoute('push.read', now()->addDays(3), ['id' => $notification->id], false)
                : null,
            'badge_count' => UserNotification::where('user_id', $notification->user_id)->whereNull('read_at')->count(),
            'important' => $this->important($type),
            'alarm' => (bool) $type?->alarm(),
            'timestamp' => $notification->created_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** Les types purement informatifs (désactivables) sont en priorité normale ; tout le reste est urgent. */
    private function important(?NotificationType $type): bool
    {
        return $type === null || ! $type->mutable();
    }

    private function type(UserNotification $notification): ?NotificationType
    {
        return NotificationType::tryFrom($notification->type);
    }
}