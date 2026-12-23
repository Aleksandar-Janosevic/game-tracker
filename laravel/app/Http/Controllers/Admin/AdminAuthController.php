<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAdmin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminAuthController extends Controller
{
    private const USERNAME = 'admin';

    public function showLogin(Request $request): View|RedirectResponse
    {
        return EnsureAdmin::check($request)
            ? redirect()->route('admin.users.index')
            : view('admin.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $expected = (string) config('services.admin.password');

        if ($expected === ''
            || ! hash_equals(self::USERNAME, $data['username'])
            || ! hash_equals($expected, $data['password'])) {
            throw ValidationException::withMessages([
                'username' => 'These credentials do not match our records.',
            ]);
        }

        $request->session()->regenerate();
        EnsureAdmin::remember($request);

        return redirect()->route('admin.users.index');
    }

    public function logout(Request $request): RedirectResponse
    {
        // Only the admin part: the same browser may also be logged in as a regular user.
        EnsureAdmin::forget($request);
        $request->session()->regenerate();

        return redirect()->route('admin.login');
    }
}
