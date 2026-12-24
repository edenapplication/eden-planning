<?php

use App\Http\Controllers\Api\AdminAuditController;
use App\Http\Controllers\Api\AdminReportTemplateController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReportScheduleController;
use App\Http\Middleware\ExtendTimeLimit;
use App\Http\Middleware\RequirePermission;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'account.usable'])->group(function () {
    Route::prefix('api')->middleware('throttle:120,1')->group(function () {
        // Rapports
        Route::get('rapports/options', [ReportController::class, 'options']);
        Route::get('rapports/planification', [ReportScheduleController::class, 'show']);
        Route::put('rapports/planification', [ReportScheduleController::class, 'update']);
        Route::get('rapports', [ReportController::class, 'index']);
        Route::post('rapports', [ReportController::class, 'store'])
            ->middleware([ExtendTimeLimit::class . ':300', 'throttle:6,1']);
        Route::get('rapports/{id}', [ReportController::class, 'show']);
        Route::patch('rapports/{id}', [ReportController::class, 'update']);
        Route::delete('rapports/{id}', [ReportController::class, 'destroy']);
        Route::post('rapports/{id}/sections/{key}/regenerer', [ReportController::class, 'regenerate'])
            ->where('key', '[a-z0-9_-]+')
            ->middleware([ExtendTimeLimit::class . ':300', 'throttle:12,1']);

        // Administration : modèles de rapport et journal d'audit
        Route::prefix('admin')->group(function () {
            Route::middleware(RequirePermission::class . ':settings.manage')->group(function () {
                Route::get('modeles-rapports', [AdminReportTemplateController::class, 'index']);
                Route::post('modeles-rapports', [AdminReportTemplateController::class, 'store']);
                Route::put('modeles-rapports/{id}', [AdminReportTemplateController::class, 'update']);
                Route::delete('modeles-rapports/{id}', [AdminReportTemplateController::class, 'destroy']);
                Route::post('modeles-rapports/{id}/defaut', [AdminReportTemplateController::class, 'setDefault']);
            });

            Route::get('journal', [AdminAuditController::class, 'index'])
                ->middleware(RequirePermission::class . ':audit.view');
        });
    });

    // Hors de /api : le mode hors connexion ne conserve pas ces fichiers sur l'appareil
    Route::get('/exports/rapports/{id}.docx', [ReportController::class, 'docx'])->middleware('throttle:20,1');
    Route::get('/exports/rapports/{id}.pdf', [ReportController::class, 'pdf'])->middleware('throttle:20,1');
});