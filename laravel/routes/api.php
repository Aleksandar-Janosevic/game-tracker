<?php

use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\ConnectController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Last step of the tracker's browser sign-in: it has no token yet, only a single-use code.
Route::post('/connect/token', [ConnectController::class, 'token'])
    ->middleware('throttle:tracker-connect')
    ->name('api.connect.token');

Route::middleware('auth:sanctum')->group(function () {
    // Used by the tracker's "Test Connection" button.
    Route::get('/user', fn (Request $request) => [
        'id' => $request->user()->id,
        'name' => $request->user()->name,
        'email' => $request->user()->email,
        'timezone' => $request->user()->preferredTimezone(),
    ])->name('api.user');

    Route::post('/sessions', [SessionController::class, 'store'])
        ->middleware(['throttle:30,1', 'abilities:sessions:write'])
        ->name('api.sessions.store');

    // Desktop tracker library: artwork + totals, rename (re-link this user's sessions), forget history.
    Route::middleware(['throttle:tracker-library', 'abilities:sessions:write'])->prefix('games')->group(function () {
        Route::post('/lookup', [GameController::class, 'lookup'])->name('api.games.lookup');
        Route::post('/rename', [GameController::class, 'rename'])->name('api.games.rename');
        Route::post('/forget', [GameController::class, 'forget'])->name('api.games.forget');
    });
});
