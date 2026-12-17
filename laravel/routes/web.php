<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GameArtController;
use App\Http\Controllers\GameController;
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
    Route::get('/reports', [DashboardController::class, 'report'])->name('reports.compile');
    Route::get('/reports/export', [DashboardController::class, 'export'])->name('reports.export');

    Route::get('/games/{game:slug}', [GameController::class, 'show'])->name('games.show');
    Route::get('/games/{game:slug}/recap', [GameController::class, 'recap'])->name('games.recap');

    Route::get('/art/{game:slug}/{type}', [GameArtController::class, 'show'])->whereIn('type', ['cover', 'hero'])->name('art');

    Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
    Route::post('/tokens', [TokenController::class, 'store'])->name('tokens.store');
    Route::delete('/tokens/{tokenId}', [TokenController::class, 'destroy'])->whereNumber('tokenId')->name('tokens.destroy');
});
