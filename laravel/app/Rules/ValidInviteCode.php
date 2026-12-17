<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Registration gate: the submitted code must match INVITE_CODE exactly.
 * An empty INVITE_CODE closes registration entirely.
 */
class ValidInviteCode implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $expected = (string) config('services.tracker.invite_code');

        if ($expected === '') {
            $fail('Registration is currently closed.');

            return;
        }

        if (! is_string($value) || ! hash_equals($expected, trim($value))) {
            $fail('That invite code is not valid.');
        }
    }
}
