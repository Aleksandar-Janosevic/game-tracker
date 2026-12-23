<?php

use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\ConnectController;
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

    Route::get('/games/{game:slug}', [GameController::class, 'show'])->name('games.show');
    Route::get('/games/{game:slug}/panel', [GameController::class, 'panel'])->name('games.panel');
    Route::get('/games/{game:slug}/recap', [GameController::class, 'recap'])->name('games.recap');

    Route::get('/art/{game:slug}/{type}', [GameArtController::class, 'show'])->whereIn('type', ['cover', 'hero'])->name('art');

    // Browser sign-in for the desktop tracker.
    Route::get('/connect', [ConnectController::class, 'show'])->name('connect');
    Route::post('/connect', [ConnectController::class, 'approve'])->middleware('throttle:10,1')->name('connect.approve');
    Route::get('/connect/done', [ConnectController::class, 'done'])->name('connect.done');

    Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
    Route::post('/tokens', [TokenController::class, 'store'])->name('tokens.store');
    Route::delete('/tokens/{tokenId}', [TokenController::class, 'destroy'])->whereNumber('tokenId')->name('tokens.destroy');
});

// Separate from user accounts: username "admin", password from ADMIN_PASSWORD.
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AdminAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:admin-login');

    Route::middleware('admin')->group(function () {
        Route::post('/logout', [AdminAuthController::class, 'logout'])->name('logout');
        Route::get('/', [AdminUserController::class, 'index'])->name('users.index');
        Route::post('/users/{user}/reset-password', [AdminUserController::class, 'resetPassword'])->whereNumber('user')->name('users.reset-password');
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->whereNumber('user')->name('users.destroy');
    });
});
