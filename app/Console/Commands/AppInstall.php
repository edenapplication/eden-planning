<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class AppInstall extends Command
{
    protected $signature = 'app:install';

    protected $description = 'Initialise une base vide : rôles, services, horaires, paramètres et comptes initiaux (pdg, admin).';

    public function handle(): int
    {
        if (User::query()->exists()) {
            $this->error('La base contient déjà des utilisateurs : installation refusée (elle réinitialiserait les mots de passe).');

            return self::FAILURE;
        }

        $password = (string) env('SEED_INITIAL_PASSWORD', '');

        if (app()->isProduction() && ($password === '' || $password === 'ChangeMe!2026')) {
            $this->error('Définissez SEED_INITIAL_PASSWORD dans .env avec un mot de passe provisoire robuste (pas la valeur par défaut), puis relancez.');

            return self::FAILURE;
        }

        $this->call('db:seed', ['--force' => true]);

        $this->info('Comptes créés : pdg et admin, avec le mot de passe provisoire de SEED_INITIAL_PASSWORD.');
        $this->info('Le changement du mot de passe est imposé à la première connexion. Supprimez ensuite cette ligne de .env.');

        return self::SUCCESS;
    }
}