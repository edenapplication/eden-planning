<?php

use App\Http\Controllers\Api\ReportController;
use App\Http\Middleware\ExtendTimeLimit;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'account.usable'])->group(function () {
    Route::prefix('api')->middleware('throttle:120,1')->group(function () {
        Route::get('rapports/options', [ReportController::class, 'options']);
        Route::get('rapports', [ReportController::class, 'index']);
        Route::post('rapports', [ReportController::class, 'store'])
            ->middleware([ExtendTimeLimit::class . ':300', 'throttle:6,1']);
        Route::get('rapports/{id}', [ReportController::class, 'show']);
        Route::patch('rapports/{id}', [ReportController::class, 'update']);
        Route::delete('rapports/{id}', [ReportController::class, 'destroy']);
        Route::post('rapports/{id}/sections/{key}/regenerer', [ReportController::class, 'regenerate'])
            ->where('key', '[a-z0-9_-]+')
            ->middleware([ExtendTimeLimit::class . ':300', 'throttle:12,1']);
    });

    // Hors de /api : le mode hors connexion ne conserve pas ces fichiers sur l'appareil
    Route::get('/exports/rapports/{id}.docx', [ReportController::class, 'docx'])->middleware('throttle:20,1');
    Route::get('/exports/rapports/{id}.pdf', [ReportController::class, 'pdf'])->middleware('throttle:20,1');
});