<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Browser sign-in for the desktop tracker (OAuth-style loopback redirect with PKCE, RFC 8252).
 *
 * The tracker listens on 127.0.0.1 and opens GET /connect. When the user approves, the browser is
 * sent back to the tracker with a short-lived code, which the tracker swaps for its token. The code
 * only ever goes to the user's own PC, and is useless without the verifier the tracker kept.
 */
class ConnectController extends Controller
{
    private const CODE_TTL_SECONDS = 120;

    /**
     * GET /connect : ask the logged-in user to approve this PC.
     */
    public function show(Request $request): View
    {
        $data = $this->connectRequest($request);

        return view('connect', [
            'connect' => $data,
            'cancelUrl' => $this->trackerUrl($data, ['error' => 'access_denied']),
        ]);
    }

    /**
     * POST /connect : approved. Send the browser back to the tracker with a single-use code.
     */
    public function approve(Request $request): RedirectResponse
    {
        $data = $this->connectRequest($request);
        $code = Str::random(64);

        Cache::put($this->cacheKey($code), [
            'user_id' => $request->user()->id,
            'name' => $data['name'],
            'code_challenge' => $data['code_challenge'],
        ], self::CODE_TTL_SECONDS);

        return redirect()->away($this->trackerUrl($data, ['code' => $code]));
    }

    /**
     * GET /connect/done : where the tracker sends the browser once it has its token.
     */
    public function done(): View
    {
        return view('connect-done');
    }

    /**
     * POST /api/connect/token : the tracker swaps its code for an API token.
     */
    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:128'],
            'code_verifier' => ['required', 'string', 'min:43', 'max:128'],
        ]);

        $grant = Cache::pull($this->cacheKey($data['code']));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $data['code_verifier'], true)), '+/', '-_'), '=');

        $user = $grant && hash_equals($grant['code_challenge'], $challenge)
            ? User::find($grant['user_id'])
            : null;

        if (! $user) {
            return response()->json(['message' => 'This sign-in has expired. Please try again.'], 400);
        }

        return response()->json([
            'token' => $user->createToken($grant['name'], TokenController::TRACKER_ABILITIES)->plainTextToken,
            'email' => $user->email,
        ], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * @return array{port: int, state: string, code_challenge: string, name: string}
     */
    private function connectRequest(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'port' => ['required', 'integer', 'between:1024,65535'],
            'state' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,128}\z/'],
            'code_challenge' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/'],
            'name' => ['nullable', 'string', 'max:64'],
        ]);

        // There is no form to go back to: these values come from the tracker.
        abort_if($validator->fails(), 400, 'Open Game Tracker on your PC and click Sign in.');

        $data = $validator->validated();

        return [
            'port' => (int) $data['port'],
            'state' => $data['state'],
            'code_challenge' => $data['code_challenge'],
            'name' => trim($data['name'] ?? '') ?: 'Desktop tracker',
        ];
    }

    /**
     * The host is fixed, so an approval can never be sent to another machine.
     */
    private function trackerUrl(array $data, array $query): string
    {
        return "http://127.0.0.1:{$data['port']}/callback?".http_build_query($query + ['state' => $data['state']]);
    }

    private function cacheKey(string $code): string
    {
        return 'tracker-connect:'.hash('sha256', $code);
    }
}
