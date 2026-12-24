<?php

namespace Database\Seeders;

use App\Enums\UserStatus;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Database\Seeder;

class InitialUsersSeeder extends Seeder
{
    public function run(): void
    {
        $password = env('SEED_INITIAL_PASSWORD', 'ChangeMe!2026');
        $schedule = WorkSchedule::where('name', 'Horaire standard')->first();

        // Noms de départ : à modifier depuis l'application après le premier accès
        $ceo = User::updateOrCreate(['login' => 'pdg'], [
            'first_name' => 'Direction',
            'last_name' => 'Générale',
            'service_id' => Service::where('code', 'DIR')->value('id'),
            'job_title' => 'Président Directeur Général',
            'hierarchy_level' => 0,
            'work_schedule_id' => $schedule?->id,
            'color' => '#0F766E',
            'status' => UserStatus::Active->value,
            'password' => $password,
            'must_change_password' => true,
        ]);

        // Niveau 5 par défaut : ajustez-le à votre grille hiérarchique
        $admin = User::updateOrCreate(['login' => 'admin'], [
            'first_name' => 'Administrateur',
            'last_name' => 'Système',
            'service_id' => Service::where('code', 'IT')->value('id'),
            'job_title' => 'Administrateur de l\'application',
            'hierarchy_level' => 5,
            'manager_id' => $ceo->id,
            'work_schedule_id' => $schedule?->id,
            'color' => '#475569',
            'status' => UserStatus::Active->value,
            'password' => $password,
            'must_change_password' => true,
        ]);

        $ceo->roles()->syncWithoutDetaching([Role::where('name', 'ceo')->value('id')]);
        $admin->roles()->syncWithoutDetaching([
            Role::where('name', 'admin')->value('id'),
            Role::where('name', 'employee')->value('id'),
        ]);
    }
}