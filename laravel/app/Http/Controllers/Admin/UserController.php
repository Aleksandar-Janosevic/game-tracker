<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(): View
    {
        return view('admin.users', [
            'users' => User::query()
                ->select(['id', 'name', 'email', 'last_login_at', 'last_login_ip'])
                ->orderByRaw('last_login_at DESC NULLS LAST')
                ->orderBy('id')
                ->paginate(50),
        ]);
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $password = Str::password(16, symbols: false);

        DB::transaction(function () use ($request, $user, $password) {
            // A new remember token invalidates "remember me" cookies.
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $this->signOut($request, $user);
        });

        return redirect()->route('admin.users.index')->with('new_password', [
            'name' => $user->name,
            'password' => $password,
        ]);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        DB::transaction(function () use ($request, $user) {
            $this->signOut($request, $user);
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            $user->delete(); // game_sessions cascade
        });

        return redirect()->route('admin.users.index')->with('status', "{$user->name} was deleted.");
    }

    private function signOut(Request $request, User $user): void
    {
        // The admin may be logged in as this user in the same browser: drop only the user part of that session.
        if (Auth::guard('web')->id() === $user->id) {
            Auth::guard('web')->logoutCurrentDevice();
        }

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }
    }
}
