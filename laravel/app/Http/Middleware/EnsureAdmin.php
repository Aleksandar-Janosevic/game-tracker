<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    private const SESSION_KEY = 'admin_auth';

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::check($request)) {
            return redirect()->route('admin.login');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public static function check(Request $request): bool
    {
        $fingerprint = self::fingerprint();

        return $fingerprint !== null
            && hash_equals($fingerprint, (string) $request->session()->get(self::SESSION_KEY));
    }

    public static function remember(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, self::fingerprint());
    }

    public static function forget(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    /**
     * Tied to the current password, so changing ADMIN_PASSWORD signs out open admin sessions.
     */
    private static function fingerprint(): ?string
    {
        $password = (string) config('services.admin.password');

        return $password === '' ? null : hash_hmac('sha256', $password, (string) config('app.key'));
    }
}
