<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            'acceptance_reminder_hours' => 24,
            'evaluation_reminder_hours' => [24, 48],
            'evaluation_reminder_repeat_days' => 3,
            'evaluation_reminder_max' => 5,
            'evaluation_reminder_window' => ['08:00', '18:00'],
            'evaluation_edit_hours' => 24,
            'recurrence_horizon_days' => 60,
            'session_days' => 30,
            'login_max_attempts' => 5,
            'login_lockout_minutes' => 15,
            'workload_threshold' => 1.0,
            'voice_max_seconds' => 60,
            'voice_daily_quota' => 30,
            'voice_languages' => ['fr', 'en'],
        ];

        foreach ($settings as $name => $value) {
            Setting::put($name, $value);
        }
    }
}