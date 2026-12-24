<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\PushSubscription;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;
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

        $payload = json_encode($this->payload($notification), JSON_UNESCAPED_UNICODE);
        $urgency = $this->type($notification)?->alarm() ? 'high' : 'normal';
        $sent = 0;

        foreach ($subscriptions as $subscription) {
            $report = $webPush->sendOneNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'contentEncoding' => $subscription->content_encoding ?: 'aes128gcm',
                    'keys' => ['p256dh' => $subscription->p256dh_key, 'auth' => $subscription->auth_token],
                ]),
                $payload,
                ['TTL' => 3600, 'urgency' => $urgency],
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

    /** Écran verrouillé : texte générique si la notification est sensible. */
    public function payload(UserNotification $notification): array
    {
        $sensitive = $notification->is_sensitive;
        $data = (array) ($notification->data ?? []);

        $url = match (true) {
            $notification->task_id !== null => '/?tache=' . $notification->task_id,
            $notification->event_id !== null => '/?evenement=' . $notification->event_id,
            ! empty($data['report_id']) => '/?rapport=' . (int) $data['report_id'],
            default => '/notifications',
        };

        return [
            'title' => $sensitive ? 'EDEN Planning' : $notification->title,
            'body' => $sensitive ? 'Vous avez une nouvelle notification.' : (string) $notification->body,
            'tag' => 'n-' . $notification->id,
            'url' => $url,
            'notification_id' => $notification->id,
            'alarm' => (bool) $this->type($notification)?->alarm(),
        ];
    }

    private function type(UserNotification $notification): ?NotificationType
    {
        return NotificationType::tryFrom($notification->type);
    }
}