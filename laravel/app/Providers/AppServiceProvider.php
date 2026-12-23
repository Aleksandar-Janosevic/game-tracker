<?php

namespace App\Providers;

use App\Http\Controllers\TokenController;
use App\Services\SteamGridDbService;
use App\Support\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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

        // The admin login guards every account, so it gets its own strict budget per client.
        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(5)->by('admin-login:'.ClientIp::for($request)));

        RateLimiter::for('tracker-connect', fn (Request $request) => Limit::perMinute(20)->by('tracker-connect:'.ClientIp::for($request)));

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // The app shell's "Tracker Setup" modal needs these on every authenticated page.
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();

            $view->with([
                'trackerDownloadUrl' => config('services.tracker.download_url'),
                'apiTokens' => $user ? TokenController::listFor($user) : [],
                'plainTextToken' => session('plain_text_token'),
            ]);
        });
    }
}
