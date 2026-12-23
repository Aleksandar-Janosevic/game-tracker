<?php

namespace App\Providers;

use App\Models\User;
use App\Nova\User as UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Nova\Menu\MenuItem;
use Laravel\Nova\Nova;
use Laravel\Nova\NovaApplicationServiceProvider;
use Laravel\Passkeys\Passkeys;

class NovaServiceProvider extends NovaApplicationServiceProvider
{
    public function register(): void
    {
        // Nova pulls these in. Their public routes (password reset, two-factor, passkeys...) are not used by this app.
        Fortify::ignoreRoutes();
        Passkeys::ignoreRoutes();

        parent::register();

        Nova::initialPath('/resources/users');
    }

    public function boot(): void
    {
        parent::boot();

        Nova::script('game-tracker', resource_path('js/nova.js'));
        Nova::withoutGlobalSearch();
        Nova::withoutNotificationCenter();
        Nova::mainMenu(fn (Request $request) => [MenuItem::resource(UserResource::class)]);
    }

    protected function fortify(): void
    {
        // Lets the admin change their own password in Nova.
        Nova::fortify()->features([Features::updatePasswords()])->register();
    }

    protected function routes(): void
    {
        // No "Forgot your password?" link: the app does not send email.
        Nova::routes()
            ->withAuthenticationRoutes()
            ->withoutPasswordResetRoutes(forgotPassword: false, resetPassword: false)
            ->withoutEmailVerificationRoutes()
            ->register();
    }

    protected function gate(): void
    {
        Gate::define('viewNova', fn (User $user) => $user->isAdmin());
    }

    /**
     * Nova lets every user in when APP_ENV=local. Check the gate everywhere instead.
     */
    protected function authorization(): void
    {
        Nova::auth(fn (Request $request) => Gate::forUser(Nova::user($request))->check('viewNova'));
    }
}
