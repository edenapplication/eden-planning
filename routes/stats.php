<?php

use App\Http\Controllers\Api\StatsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'account.usable'])->group(function () {
    Route::get('/api/statistiques', [StatsController::class, 'index'])->middleware('throttle:60,1');

    // Hors de /api : le mode hors connexion ne conserve pas ces fichiers sur l'appareil
    Route::get('/exports/statistiques.xlsx', [StatsController::class, 'xlsx'])->middleware('throttle:10,1');
    Route::get('/exports/statistiques.pdf', [StatsController::class, 'pdf'])->middleware('throttle:10,1');
});