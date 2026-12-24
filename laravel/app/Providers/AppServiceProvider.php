<?php

namespace App\Providers;

use App\Http\Controllers\TokenController;
use App\Models\GameSession;
use App\Services\SteamGridDbService;
use App\Support\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SteamGridDbService::class, fn () => SteamGridDbService::fromConfig());
    }

    public function boot(): void
    {
        // Separate budget from session uploads, so a library refresh never delays syncing playtime.
        RateLimiter::for('tracker-library', fn (Request $request) => Limit::perMinute(30)->by('library:'.($request->user()?->id ?? $request->ip())));

        RateLimiter::for('tracker-connect', fn (Request $request) => Limit::perMinute(20)->by('tracker-connect:'.ClientIp::for($request)));

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // Only ever finds the signed-in user's own sessions; anyone else's is a 404.
        Route::pattern('gameSession', '[0-9]{1,18}');
        Route::bind('gameSession', fn (string $id) => GameSession::query()->ownedBy(auth()->user())->findOrFail($id));

        // The app shell's "Tracker Setup" modal needs these on every authenticated page.
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();

            $view->with([
                'trackerDownloadUrl' => config('services.tracker.download_url'),
                'apiTokens' => $user ? TokenController::listFor($user) : [],
            ]);
        });
    }
}
