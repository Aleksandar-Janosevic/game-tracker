<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateProfileRequest;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * The signed-in user's own account: details, password, deletion.
 */
class AccountController extends Controller
{
    public function edit(): View
    {
        return view('account', ['timezones' => DateTimeZone::listIdentifiers()]);
    }

    public function update(UpdateProfileRequest $request): RedirectResponse
    {
        $request->user()->update($request->safe(['name', 'email', 'timezone']));

        return back()->with('status', 'Details saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $request->user();
        $guard = Auth::guard('web');
        $remembered = $request->hasCookie($guard->getRecallerName());

        $user->changePassword($data['password']);

        // Keep this browser signed in, with a new session and (if it had one) a new "remember me" cookie.
        $guard->login($user, $remembered);

        return back()->with('status', 'Password changed. Other browsers have been logged out.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Someone else could otherwise register the freed admin email and get into the admin panel.
        abort_if($user->isAdmin(), 403, 'The admin account can\'t be deleted.');

        $request->validate(['delete_password' => ['required', 'string', 'current_password']], [
            'delete_password.current_password' => 'The password is incorrect.',
        ], ['delete_password' => 'password']);

        Auth::guard('web')->logout();
        $user->delete();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Your account has been deleted.');
    }
}
