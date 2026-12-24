<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('tasks:tick')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::command('tasks:remind')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::command('events:remind')->everyMinute()->withoutOverlapping()->runInBackground();
Schedule::command('tasks:generate-recurrences')->dailyAt('00:30')->withoutOverlapping();
Schedule::command('reports:run-schedules')->hourly()->withoutOverlapping(60)->runInBackground();