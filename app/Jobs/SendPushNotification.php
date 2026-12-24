<?php

namespace App\Jobs;

use App\Models\UserNotification;
use App\Services\PushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPushNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $notificationId)
    {
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(PushService $push): void
    {
        $notification = UserNotification::find($this->notificationId);

        // Déjà lue dans l'application ou déjà poussée : inutile de pousser
        if (! $notification || $notification->read_at || $notification->sent_at) {
            return;
        }

        $push->send($notification);
    }
}