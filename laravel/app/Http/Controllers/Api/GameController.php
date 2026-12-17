<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\GameSession;
use App\Services\GameCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Endpoints the desktop tracker uses for its library grid.
 *
 * The tracker identifies a game the way it reports sessions: by (title, executable).
 * The games table is a shared catalog, so a "rename" never edits a catalog row that other
 * users see. It re-points this user's sessions at the catalog game for the new title
 * (creating it, with SteamGridDB artwork, if needed). Future sessions use the new title too.
 */
class GameController extends Controller
{
    public function __construct(private readonly GameCatalogService $catalog) {}

    /**
     * POST /api/games/lookup  {games: [{title, executable}, ...]} (max 25)
     *
     * Resolves each game in the catalog (creating it and fetching artwork the first time)
     * and returns artwork URLs plus this user's totals for it.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'games' => ['required', 'array', 'min:1', 'max:25'],
            'games.*.title' => ['required', 'string', 'max:255'],
            'games.*.executable' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $resolved = [];

        foreach ($data['games'] as $item) {
            $game = $this->catalog->findForUser($user, $item['title'], $item['executable'])
                ?? $this->catalog->resolve($item['title'], $item['executable']);
            $this->catalog->retryMissingArtwork($game);
            $resolved[] = [$item, $game];
        }

        $ids = array_unique(array_map(fn ($pair) => $pair[1]->id, $resolved));
        $totals = GameSession::query()
            ->ownedBy($user)
            ->whereIn('game_id', $ids)
            ->groupBy('game_id')
            ->select('game_id', DB::raw('SUM(duration_seconds) AS seconds'), DB::raw('COUNT(*) AS sessions'), DB::raw('MAX(started_at) AS last_played_at'))
            ->get()
            ->keyBy('game_id');

        return response()->json([
            'data' => array_map(function ($pair) use ($totals) {
                [$item, $game] = $pair;
                $t = $totals->get($game->id);

                return [
                    'title' => $item['title'],
                    'executable' => $item['executable'],
                    'game' => self::present($game),
                    'total_seconds' => (int) ($t->seconds ?? 0),
                    'sessions_count' => (int) ($t->sessions ?? 0),
                    'last_played_at' => $t?->last_played_at ? Carbon::parse($t->last_played_at, 'UTC')->toIso8601String() : null,
                ];
            }, $resolved),
        ]);
    }

    /**
     * POST /api/games/rename  {title, executable, new_title}
     *
     * Moves this user's sessions from the game they had under `title` to the catalog game
     * for `new_title`. Other users' sessions and the shared catalog rows are untouched.
     */
    public function rename(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'executable' => ['required', 'string', 'max:255'],
            'new_title' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $from = $this->catalog->findForUser($user, $data['title'], $data['executable']);
        $target = $this->catalog->resolveByTitle($data['new_title'], $data['executable']);

        $moved = 0;
        if ($from && $from->id !== $target->id) {
            $moved = GameSession::query()->ownedBy($user)->where('game_id', $from->id)->update(['game_id' => $target->id]);
        }

        return response()->json([
            'moved_sessions' => $moved,
            'game' => self::present($target->refresh()),
        ]);
    }

    /**
     * POST /api/games/forget  {title, executable}
     *
     * Permanently deletes this user's play history for the game. The catalog row stays.
     */
    public function forget(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'executable' => ['required', 'string', 'max:255'],
        ]);

        $game = $this->catalog->findForUser($request->user(), $data['title'], $data['executable']);
        $deleted = $game
            ? GameSession::query()->ownedBy($request->user())->where('game_id', $game->id)->delete()
            : 0;

        return response()->json(['deleted_sessions' => $deleted]);
    }

    /**
     * @return array{id: int, slug: string, title: string, icon_url: ?string, cover_url: ?string, hero_url: ?string}
     */
    private static function present(Game $game): array
    {
        return [
            'id' => $game->id,
            'slug' => $game->slug,
            'title' => $game->title,
            'icon_url' => $game->icon_url,
            'cover_url' => $game->cover_url,
            'hero_url' => $game->hero_url,
        ];
    }
}
