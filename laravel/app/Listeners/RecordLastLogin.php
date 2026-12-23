<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\ClientIp;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;

class RecordLastLogin
{
    public function __construct(private Request $request) {}

    /**
     * Fires for the login form, registration and "remember me" logins.
     */
    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            $event->user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => ClientIp::for($this->request),
            ])->save();
        }
    }
}
