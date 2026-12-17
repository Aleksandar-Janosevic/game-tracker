<?php

use App\Http\Controllers\Api\SessionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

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
});
