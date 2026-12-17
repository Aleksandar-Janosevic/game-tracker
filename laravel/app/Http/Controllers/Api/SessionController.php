<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGameSessionRequest;
use App\Models\GameSession;
use App\Services\GameCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class SessionController extends Controller
{
    public function __construct(private readonly GameCatalogService $catalog) {}

    /**
     * POST /api/sessions
     *
     * Idempotent on session_uuid: replaying the same finished session returns 200 with the
     * stored row instead of creating a duplicate. A brand new session returns 201.
     */
    public function store(StoreGameSessionRequest $request): JsonResponse
    {
        $user = $request->user();
        $uuid = Str::lower($request->string('session_uuid')->toString());

        // Fast path for retries: no game lookup, no SteamGridDB call.
        $existing = GameSession::query()->where('session_uuid', $uuid)->first();

        if ($existing) {
            return $this->respond($existing, $user->id, created: false);
        }

        $game = $this->catalog->resolve(
            $request->string('title')->toString(),
            $request->string('executable')->toString(),
        );

        $session = GameSession::firstOrCreate(
            ['session_uuid' => $uuid],
            [
                'user_id' => $user->id,
                'game_id' => $game->id,
                'started_at' => $request->startedAt(),
                'ended_at' => $request->endedAt(),
                'duration_seconds' => $request->durationSeconds(),
            ],
        );

        return $this->respond($session, $user->id, created: $session->wasRecentlyCreated);
    }

    private function respond(GameSession $session, int $userId, bool $created): JsonResponse
    {
        // A UUID that belongs to someone else is a conflict, never a leak of their data.
        if ($session->user_id !== $userId) {
            return response()->json(['message' => 'This session_uuid is already in use.'], 409);
        }

        $session->loadMissing('game');

        return response()->json([
            'created' => $created,
            'data' => [
                'id' => $session->id,
                'session_uuid' => $session->session_uuid,
                'started_at' => $session->started_at->toIso8601String(),
                'ended_at' => $session->ended_at->toIso8601String(),
                'duration_seconds' => $session->duration_seconds,
                'game' => [
                    'id' => $session->game->id,
                    'slug' => $session->game->slug,
                    'title' => $session->game->title,
                    'cover_url' => $session->game->cover_url,
                    'hero_url' => $session->game->hero_url,
                ],
            ],
        ], $created ? 201 : 200);
    }
}
