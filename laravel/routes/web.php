<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\ConnectController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GameArtController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\GameSessionController;
use App\Http\Controllers\TokenController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/stats/series', [DashboardController::class, 'series'])->name('stats.series');
    Route::get('/recap', [DashboardController::class, 'recap'])->name('recap');

    Route::get('/games/{game:slug}', [GameController::class, 'show'])->name('games.show');
    Route::get('/games/{game:slug}/panel', [GameController::class, 'panel'])->name('games.panel');
    Route::get('/games/{game:slug}/recap', [GameController::class, 'recap'])->name('games.recap');

    Route::middleware('throttle:60,1')->group(function () {
        Route::put('/sessions/{gameSession}', [GameSessionController::class, 'update'])->name('sessions.update');
        Route::delete('/sessions/{gameSession}', [GameSessionController::class, 'destroy'])->name('sessions.destroy');
    });

    Route::get('/art/{game:slug}/{type}', [GameArtController::class, 'show'])->whereIn('type', ['cover', 'hero'])->name('art');

    Route::get('/account', [AccountController::class, 'edit'])->name('account');
    Route::middleware('throttle:10,1')->group(function () {
        Route::put('/account', [AccountController::class, 'update'])->name('account.update');
        Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('account.password');
        Route::delete('/account', [AccountController::class, 'destroy'])->name('account.destroy');
    });

    // Browser sign-in for the desktop tracker.
    Route::get('/connect', [ConnectController::class, 'show'])->name('connect');
    Route::post('/connect', [ConnectController::class, 'approve'])->middleware('throttle:10,1')->name('connect.approve');
    Route::get('/connect/done', [ConnectController::class, 'done'])->name('connect.done');

    Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
    Route::delete('/tokens/{tokenId}', [TokenController::class, 'destroy'])->whereNumber('tokenId')->name('tokens.destroy');
});
