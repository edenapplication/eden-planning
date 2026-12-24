<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class PushGenerateVapid extends Command
{
    protected $signature = 'push:generate-vapid';

    protected $description = 'Génère une paire de clés VAPID pour les notifications push.';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();

        $this->line('Ajoutez ces lignes à votre fichier .env (la clé privée est un secret) :');
        $this->newLine();
        $this->line('VAPID_SUBJECT=mailto:votre.adresse@exemple.com');
        $this->line('VAPID_PUBLIC_KEY=' . $keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY=' . $keys['privateKey']);

        return self::SUCCESS;
    }
}