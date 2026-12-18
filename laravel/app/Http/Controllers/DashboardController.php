<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportFilterRequest;
use App\Models\GameSession;
use App\Models\User;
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
        $user = $request->user();

        return view('dashboard', [
            'library' => $this->stats->library($user),
            'yearlyRecap' => $this->yearlyRecapFor($user, $request->boolean('yearly_recap')),
        ]);
    }

    /**
     * The yearly recap banner pops up from December 20 (user's local date) until the end of the year;
     * the browser remembers when it was closed so it shows once per year. ?yearly_recap=1 previews it any day.
     *
     * @return array<string, mixed>|null
     */
    private function yearlyRecapFor(User $user, bool $preview): ?array
    {
        $today = now($user->preferredTimezone());

        if (! $preview && ! ($today->month === 12 && $today->day >= 20)) {
            return null;
        }

        $recap = $this->stats->compileRecap($user, 'year');

        return $recap['games'] ? $recap + ['preview' => $preview, 'year' => $today->year] : null;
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
