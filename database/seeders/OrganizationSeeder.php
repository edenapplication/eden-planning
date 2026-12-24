<?php

namespace Database\Seeders;

use App\Models\Holiday;
use App\Models\Service;
use App\Models\TaskCategory;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleDay;
use Illuminate\Database\Seeder;

class OrganizationSeeder extends Seeder
{
    public function run(): void
    {
        // Services : valeurs de départ, modifiables ensuite
        $services = [
            'DIR' => 'Direction Générale',
            'ADM' => 'Administration',
            'TER' => 'Terrain et dossiers',
            'IT' => 'Service informatique',
        ];

        foreach ($services as $code => $name) {
            Service::updateOrCreate(['code' => $code], ['name' => $name]);
        }

        // Horaire standard supposé : lundi-vendredi 08:00-17:00, pause 12:00-13:00 (à ajuster)
        $schedule = WorkSchedule::firstOrCreate(['name' => 'Horaire standard']);

        foreach (range(1, 7) as $weekday) {
            $working = $weekday <= 5;

            WorkScheduleDay::updateOrCreate(
                ['work_schedule_id' => $schedule->id, 'weekday' => $weekday],
                [
                    'is_working' => $working,
                    'start_time' => $working ? '08:00:00' : null,
                    'end_time' => $working ? '17:00:00' : null,
                    'break_start' => $working ? '12:00:00' : null,
                    'break_end' => $working ? '13:00:00' : null,
                ]
            );
        }

        // Jours fériés fixes du Cameroun. Les fêtes mobiles (Vendredi saint, Ascension,
        // fêtes musulmanes...) changent chaque année : l'administrateur les saisit.
        $holidays = [
            ['2026-12-25', 'Noël'],
            ['2027-01-01', 'Jour de l\'An'],
            ['2027-02-11', 'Fête de la Jeunesse'],
            ['2027-05-01', 'Fête du Travail'],
            ['2027-05-20', 'Fête nationale'],
            ['2027-08-15', 'Assomption'],
            ['2027-12-25', 'Noël'],
        ];

        foreach ($holidays as [$date, $name]) {
            Holiday::updateOrCreate(['date' => $date], ['name' => $name, 'is_recurring' => true]);
        }

        foreach (['Administratif', 'Terrain', 'Rendez-vous', 'Dossier client', 'Réunion', 'Autre'] as $category) {
            TaskCategory::firstOrCreate(['name' => $category]);
        }
    }
}