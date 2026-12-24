<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReportFilterRequest;
use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use App\Services\StatsCompilerService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class GameController extends Controller
{
    public function __construct(private readonly StatsCompilerService $stats) {}

    /**
     * GET /games/{game:slug} : per-game KPIs, trend series and a paginated
     * session table. Only reachable for games the user has played.
     *
     * View data: game, kpis, series, recap, sessions (LengthAwarePaginator of GameSession),
     * range, ranges, periods, timezone.
     */
    public function show(ReportFilterRequest $request, Game $game): View
    {
        return view('games.show', $this->pageData($request, $game, asPanel: false));
    }

    /**
     * GET /games/{game:slug}/panel : the same stats as a bare HTML fragment, loaded under the
     * library grid when a cover is clicked. Session pagination links stay inside the panel.
     */
    public function panel(ReportFilterRequest $request, Game $game): View
    {
        return view('games._panel', $this->pageData($request, $game, asPanel: true));
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(ReportFilterRequest $request, Game $game, bool $asPanel): array
    {
        $user = $request->user();
        $this->ensurePlayed($user, $game);

        $query = $this->stats->reportSessionsQuery($user, gameId: $game->id);
        $sessions = $query->paginate(25);

        // Deleting the only session on the last page leaves that page empty.
        if ($sessions->isEmpty()) {
            $sessions = $query->paginate(25, page: $sessions->lastPage());
        }

        $sessions->withQueryString();

        if ($asPanel) {
            $sessions->withPath(route('games.panel', $game->slug));
        }

        return [
            ...$this->stats->gameOverview($user, $game, $request->range()),
            'gameModel' => $game,
            'recap' => $this->stats->compileRecap($user, 'year', $game->id),
            'sessions' => $sessions,
            'range' => $request->range(),
            'ranges' => StatsCompilerService::RANGES,
            'periods' => StatsCompilerService::PERIODS,
            'timezone' => $user->preferredTimezone(),
            'asPanel' => $asPanel,
        ];
    }

    /**
     * GET /games/{game:slug}/recap?period=week|month|year|all : single-game recap card data.
     */
    public function recap(ReportFilterRequest $request, Game $game): JsonResponse
    {
        $this->ensurePlayed($request->user(), $game);

        return response()->json(
            $this->stats->compileRecap($request->user(), $request->period(), $game->id)
        );
    }

    /**
     * The catalog is shared, but a user only sees pages for games in their own history.
     */
    private function ensurePlayed(User $user, Game $game): void
    {
        abort_unless(
            GameSession::query()->ownedBy($user)->where('game_id', $game->id)->exists(),
            404
        );
    }
}
