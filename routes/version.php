<?php

use App\Support\AppBuild;
use Illuminate\Support\Facades\Route;

// Public et sans donnée sensible (un simple code de 12 caractères) :
// permet à l'application ouverte de savoir qu'une nouvelle version est installée.
Route::get('/version.json', fn () => response()->json(['build' => AppBuild::id()])
    ->header('Cache-Control', 'no-store, max-age=0'))
    ->middleware('throttle:120,1');