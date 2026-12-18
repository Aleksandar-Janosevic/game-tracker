<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportFilterRequest;
use App\Models\GameSession;
use App\Services\StatsCompilerService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(private readonly StatsCompilerService $stats) {}

    /**
     * GET / : the game library. Playtime numbers live on each game's page.
     *
     * View data: library.
     */
    public function index(ReportFilterRequest $request): View
    {
        return view('dashboard', [
            'library' => $this->stats->library($request->user()),
        ]);
    }

    /**
     * GET /stats/series?range=7d|30d|90d|1y&game_id= : chart data for range switching.
     */
    public function series(ReportFilterRequest $request): JsonResponse
    {
        return response()->json(
            $this->stats->playtimeSeries($request->user(), $request->range(), $request->gameId())
        );
    }

    /**
     * GET /recap?period=week|month|year|all&game_id= : recap card data for all games, or one game.
     */
    public function recap(ReportFilterRequest $request): JsonResponse
    {
        // The catalog is shared, so only allow a single-game card for a game in this user's own history.
        abort_if(
            $request->gameId() !== null
                && ! GameSession::query()->ownedBy($request->user())->where('game_id', $request->gameId())->exists(),
            404
        );

        return response()->json(
            $this->stats->compileRecap($request->user(), $request->period(), $request->gameId())
        );
    }
}
