<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The PCs connected to an account. Each has a Sanctum token, created by ConnectController.
 */
class TokenController extends Controller
{
    /** Ability required by POST /api/sessions. */
    public const TRACKER_ABILITIES = ['sessions:write'];

    /**
     * GET /tokens : the user's active tokens (never the secrets).
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => self::listFor($request->user()),
        ]);
    }

    /**
     * DELETE /tokens/{tokenId} : revoke one of the user's own tokens.
     */
    public function destroy(Request $request, int $tokenId): JsonResponse|RedirectResponse
    {
        $deleted = $request->user()->tokens()->whereKey($tokenId)->delete();

        abort_if($deleted === 0, 404);

        return $request->expectsJson()
            ? response()->json(['revoked' => true])
            : back()->with('status', 'PC disconnected.');
    }

    /**
     * @return list<array{id: int, name: string, abilities: array, last_used_at: ?string, created_at: ?string}>
     */
    public static function listFor($user): array
    {
        return $user->tokens()
            ->latest()
            ->get()
            ->map(fn (PersonalAccessToken $t) => self::present($t))
            ->all();
    }

    /**
     * @return array{id: int, name: string, abilities: array, last_used_at: ?string, created_at: ?string}
     */
    private static function present(PersonalAccessToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
        ];
    }
}
