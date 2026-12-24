<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateGameSessionRequest;
use App\Models\GameSession;
use Illuminate\Http\JsonResponse;

/**
 * Corrections to the user's own recorded sessions, e.g. a game that was left open overnight.
 * The route binding only finds the signed-in user's sessions.
 */
class GameSessionController extends Controller
{
    /**
     * PUT /sessions/{gameSession}  {started_at, ended_at}
     */
    public function update(UpdateGameSessionRequest $request, GameSession $gameSession): JsonResponse
    {
        // Untouched times keep the tracked duration, which can be shorter than start to end.
        if ($request->timesChanged()) {
            $start = $request->startedAt();
            $end = $request->endedAt();

            $gameSession->update([
                'started_at' => $start,
                'ended_at' => $end,
                'duration_seconds' => (int) $start->diffInSeconds($end),
            ]);
        }

        return response()->json(['duration_seconds' => $gameSession->duration_seconds]);
    }

    /**
     * DELETE /sessions/{gameSession}. A game without sessions has no page any more, so the response
     * says whether there is one to go back to.
     */
    public function destroy(GameSession $gameSession): JsonResponse
    {
        $gameSession->delete();

        return response()->json([
            'game_has_sessions' => GameSession::query()
                ->where('user_id', $gameSession->user_id)
                ->where('game_id', $gameSession->game_id)
                ->exists(),
        ]);
    }
}
