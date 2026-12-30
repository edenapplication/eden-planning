<?php

use App\Http\Controllers\Api\AdminCatalogController;
use App\Http\Controllers\Api\AdminPlanningController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AgendaController;
use App\Http\Controllers\Api\DirectoryController;
use App\Http\Controllers\Api\HomeController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\RecurrenceController;
use App\Http\Controllers\Api\TaskActionController;
use App\Http\Controllers\Api\TaskCollaborationController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TaskRequestController;
use App\Http\Controllers\Api\TaskReviewController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\VoiceController;
use App\Http\Middleware\ExtendTimeLimit;
use App\Http\Middleware\RequirePermission;
use Illuminate\Support\Facades\Route;

Route::pattern('task', '[0-9]+');
Route::pattern('id', '[0-9]+');
Route::pattern('user', '[0-9]+');
Route::pattern('voice', '[0-9]+');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', 'account.usable'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/mot-de-passe', [PasswordController::class, 'edit'])->name('password.change');
    Route::put('/mot-de-passe', [PasswordController::class, 'update'])->name('password.update');

    // Application (le routage interne se fait côté navigateur, avec #/...)
    Route::get('/', fn () => view('app'))->name('dashboard');
    Route::get('/notifications', fn () => view('app'))->name('notifications.page');

    // --- Voix ---
    Route::get('/voix', [VoiceController::class, 'page'])->name('voice.page');
    Route::post('/voix/transcrire', [VoiceController::class, 'transcribe'])
        ->middleware([ExtendTimeLimit::class . ':300', 'throttle:20,1'])->name('voice.transcribe');
    Route::post('/voix/{voice}/extraire', [VoiceController::class, 'reextract'])
        ->middleware([ExtendTimeLimit::class . ':300', 'throttle:20,1'])->name('voice.reextract');
    Route::post('/voix/{voice}/completer', [VoiceController::class, 'complete'])
        ->middleware([ExtendTimeLimit::class . ':300', 'throttle:20,1'])->name('voice.complete');
    Route::post('/voix/{voice}/apercu', [VoiceController::class, 'preview'])->name('voice.preview');
    Route::post('/voix/{voice}/confirmer', [VoiceController::class, 'confirm'])->name('voice.confirm');
    Route::post('/voix/{voice}/abandonner', [VoiceController::class, 'discard'])->name('voice.discard');

    // --- API JSON (session + en-têtes Accept: application/json et X-CSRF-TOKEN) ---
    Route::prefix('api')->middleware('throttle:120,1')->group(function () {
        Route::get('moi', [DirectoryController::class, 'me'])->name('api.me');
        Route::get('accueil', [HomeController::class, 'index']);
        Route::get('utilisateurs', [DirectoryController::class, 'users']);
        Route::get('categories', [AdminCatalogController::class, 'publicCategories']);
        Route::get('agenda', [AgendaController::class, 'index']);

        // Tâches
        Route::get('taches', [TaskController::class, 'index']);
        Route::post('taches', [TaskController::class, 'store']);
        Route::post('taches/apercu', [TaskController::class, 'preview']);
        Route::get('taches/{task}', [TaskController::class, 'show']);
        Route::patch('taches/{task}', [TaskController::class, 'update']);
        Route::get('taches/{task}/historique', [TaskController::class, 'history']);

        // Cycle de vie
        Route::post('taches/{task}/accepter', [TaskActionController::class, 'accept']);
        Route::post('taches/{task}/refuser', [TaskActionController::class, 'reject']);
        Route::post('taches/{task}/demarrer', [TaskActionController::class, 'start']);
        Route::post('taches/{task}/pause', [TaskActionController::class, 'pause']);
        Route::post('taches/{task}/reprendre', [TaskActionController::class, 'resume']);
        Route::post('taches/{task}/terminer', [TaskActionController::class, 'complete']);
        Route::post('taches/{task}/suspendre', [TaskActionController::class, 'suspend']);
        Route::post('taches/{task}/lever-suspension', [TaskActionController::class, 'liftSuspension']);
        Route::post('taches/{task}/annuler', [TaskActionController::class, 'cancel']);
        Route::post('taches/{task}/reattribuer', [TaskActionController::class, 'reassign']);

        // Transferts et prolongations
        Route::post('taches/{task}/transferts', [TaskRequestController::class, 'requestTransfer']);
        Route::post('transferts/{id}/decision', [TaskRequestController::class, 'decideTransfer']);
        Route::delete('transferts/{id}', [TaskRequestController::class, 'cancelTransfer']);
        Route::post('taches/{task}/prolongations', [TaskRequestController::class, 'requestExtension']);
        Route::post('prolongations/{id}/decision', [TaskRequestController::class, 'decideExtension']);
        Route::delete('prolongations/{id}', [TaskRequestController::class, 'cancelExtension']);

        // Évaluation et « à refaire »
        Route::post('taches/{task}/evaluation', [TaskReviewController::class, 'evaluate']);
        Route::put('taches/{task}/evaluation', [TaskReviewController::class, 'editEvaluation']);
        Route::post('taches/{task}/refaire', [TaskReviewController::class, 'rework']);

        // Commentaires et partage
        Route::get('taches/{task}/commentaires', [TaskCollaborationController::class, 'comments']);
        Route::post('taches/{task}/commentaires', [TaskCollaborationController::class, 'addComment']);
        Route::put('taches/{task}/partage', [TaskCollaborationController::class, 'share']);
        Route::delete('taches/{task}/partage/{user}', [TaskCollaborationController::class, 'unshare']);

        // Récurrences
        Route::post('recurrences/{id}/arreter', [RecurrenceController::class, 'end']);

        // Notifications
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/lues', [NotificationController::class, 'markAllRead']);
        Route::get('notifications/cle-push', [NotificationController::class, 'pushKey']);
        Route::post('notifications/abonnements', [NotificationController::class, 'subscribe']);
        Route::delete('notifications/abonnements', [NotificationController::class, 'unsubscribe']);
        Route::get('notifications/preferences', [NotificationController::class, 'preferences']);
        Route::put('notifications/preferences', [NotificationController::class, 'updatePreferences']);
        Route::post('notifications/test', [NotificationController::class, 'test'])->middleware('throttle:5,1');
        Route::post('notifications/{id}/lue', [NotificationController::class, 'markRead']);

        // --- Administration ---
        Route::prefix('admin')->group(function () {
            Route::get('references', [AdminUserController::class, 'references'])
                ->middleware(RequirePermission::class . ':users.manage,schedules.manage');

            Route::middleware(RequirePermission::class . ':users.manage')->group(function () {
                Route::get('utilisateurs', [AdminUserController::class, 'index']);
                Route::post('utilisateurs', [AdminUserController::class, 'store']);
                Route::put('utilisateurs/{id}', [AdminUserController::class, 'update']);
                Route::post('utilisateurs/{id}/mot-de-passe', [AdminUserController::class, 'resetPassword']);
                Route::post('utilisateurs/{id}/statut', [AdminUserController::class, 'setStatus']);
                Route::post('services', [AdminUserController::class, 'storeService']);
                Route::put('services/{id}', [AdminUserController::class, 'updateService']);
            });

            Route::middleware(RequirePermission::class . ':schedules.manage')->group(function () {
                Route::get('horaires', [AdminPlanningController::class, 'schedules']);
                Route::post('horaires', [AdminPlanningController::class, 'storeSchedule']);
                Route::put('horaires/{id}', [AdminPlanningController::class, 'updateSchedule']);
                Route::delete('horaires/{id}', [AdminPlanningController::class, 'destroySchedule']);
                Route::get('absences', [AdminPlanningController::class, 'absences']);
                Route::post('absences', [AdminPlanningController::class, 'storeAbsence']);
                Route::delete('absences/{id}', [AdminPlanningController::class, 'destroyAbsence']);
            });

            Route::middleware(RequirePermission::class . ':holidays.manage')->group(function () {
                Route::get('feries', [AdminPlanningController::class, 'holidays']);
                Route::post('feries', [AdminPlanningController::class, 'storeHoliday']);
                Route::delete('feries/{id}', [AdminPlanningController::class, 'destroyHoliday']);
            });

            Route::middleware(RequirePermission::class . ':settings.manage')->group(function () {
                Route::get('categories', [AdminCatalogController::class, 'categories']);
                Route::post('categories', [AdminCatalogController::class, 'storeCategory']);
                Route::put('categories/{id}', [AdminCatalogController::class, 'updateCategory']);
                Route::delete('categories/{id}', [AdminCatalogController::class, 'destroyCategory']);
                Route::get('parametres', [AdminCatalogController::class, 'settings']);
                Route::put('parametres', [AdminCatalogController::class, 'updateSettings']);
            });
        });
    });
});

require __DIR__ . '/events.php';
require __DIR__ . '/stats.php';
require __DIR__ . '/reports.php';
require __DIR__ . '/version.php';
require __DIR__ . '/push.php';