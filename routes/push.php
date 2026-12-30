<?php

use App\Http\Controllers\PushActionController;
use Illuminate\Support\Facades\Route;

// Lien signé et temporaire inclus dans chaque notification : « Marquer comme lu » sans ouvrir l'application
Route::get('/push/lue/{id}', [PushActionController::class, 'read'])
    ->whereNumber('id')
    ->middleware(['signed:relative', 'throttle:120,1'])
    ->name('push.read');

Route::post('/api/notifications/test-differe', [PushActionController::class, 'delayedTest'])
    ->middleware(['auth', 'account.usable', 'throttle:6,1']);