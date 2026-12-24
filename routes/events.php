<?php

use App\Http\Controllers\Api\EventController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'account.usable'])->group(function () {
    Route::prefix('api')->middleware('throttle:120,1')->group(function () {
        Route::get('evenements', [EventController::class, 'index']);
        Route::post('evenements', [EventController::class, 'store']);
        Route::get('evenements/{id}', [EventController::class, 'show']);
        Route::patch('evenements/{id}', [EventController::class, 'update']);
        Route::post('evenements/{id}/annuler', [EventController::class, 'cancel']);
        Route::post('evenements/{id}/reponse', [EventController::class, 'respond']);
    });
});