<?php

use Laravel\Fortify\Features;

// Fortify only powers Nova's login page. Everything not listed here keeps the package default.
return [

    // Emails are stored lowercase (see AuthController::normalizeEmail).
    'lowercase_usernames' => true,

    // No registration, password reset, two-factor or passkeys.
    'features' => [
        Features::updatePasswords(),
    ],

];
