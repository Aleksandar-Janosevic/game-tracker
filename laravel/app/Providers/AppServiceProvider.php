<?php

namespace App\Providers;

use App\Http\Controllers\TokenController;
use App\Services\SteamGridDbService;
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
