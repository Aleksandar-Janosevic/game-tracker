<?php

namespace App\Services;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only analytics over a single user's game_sessions.
 *
 * Every query is scoped to one user_id. Aggregation happens in PostgreSQL
 * (SUM, COUNT, AVG, DATE_TRUNC, EXTRACT, generate_series, window functions);
 * PHP only shapes the rows into arrays that Blade, CSV and JSON can consume directly.
 *
 * Time handling: started_at/ended_at are stored in UTC. Buckets (days, weeks, months,
 * hours) are computed in the user's own timezone, and a session counts toward the
 * local day/period in which it started. Weeks start on Monday.
 *
 * Returned date values are CarbonImmutable instances in the user's timezone, so Blade can
 * call ->format() / ->diffForHumans() and json_encode() yields ISO 8601 strings.
 */
class StatsCompilerService
{
    public const RANGES = ['7d', '30d', '90d', '1y'];

    public const PERIODS = ['week', 'month', 'year', 'all'];

    /* ---------------------------------------------------------------------
     | Bundles used by controllers
     * --------------------------------------------------------------------- */

    /**
     * Everything the main dashboard needs in one call.
     *
     * @return array{kpis: array, series: array, top_games: array, library: array}
     */
    public function dashboard(User $user, string $range = '30d'): array
    {
        return [
            'kpis' => $this->kpis($user),
            'series' => $this->playtimeSeries($user, $range),
            'top_games' => $this->topGames($user, 10),
            'library' => $this->library($user),
        ];
    }

    /**
     * Everything the game detail page needs (sessions table is paginated separately).
     *
     * @return array{game: array, kpis: array, series: array}
     */
    public function gameOverview(User $user, Game $game, string $range = '30d'): array
    {
        return [
            'game' => $this->gameSummary($game),
            'kpis' => $this->kpis($user, $game->id),
            'series' => $this->playtimeSeries($user, $range, $game->id),
        ];
    }

    /* ---------------------------------------------------------------------
     | KPIs
     * --------------------------------------------------------------------- */

    /**
     * Global KPIs, or per-game KPIs when $gameId is given.
     *
     * week_delta_percent compares this calendar week so far with the whole of last week.
     * It is null when last week had no playtime but this week does (nothing to compare to).
     *
     * @return array{
     *     total_seconds: int, total_hours: float,
     *     this_week_seconds: int, last_week_seconds: int, week_delta_percent: ?float,
     *     last_session: ?array, last_opened_at: ?CarbonImmutable,
     *     total_sessions: int, avg_session_seconds: int
     * }
     */
    public function kpis(User $user, ?int $gameId = null): array
    {
        $tz = $user->preferredTimezone();
        $thisWeekStart = CarbonImmutable::now($tz)->startOfWeek(CarbonInterface::MONDAY);
        $lastWeekStart = $thisWeekStart->subWeek();
        $nextWeekStart = $thisWeekStart->addWeek();

        $row = $this->sessions($user, $gameId)
            ->selectRaw('COALESCE(SUM(duration_seconds), 0) AS total_seconds')
            ->selectRaw('COUNT(*) AS total_sessions')
            ->selectRaw('COALESCE(ROUND(AVG(duration_seconds)), 0) AS avg_session_seconds')
            ->selectRaw(
                'COALESCE(SUM(duration_seconds) FILTER (WHERE started_at >= ? AND started_at < ?), 0) AS this_week_seconds',
                [$this->utc($thisWeekStart), $this->utc($nextWeekStart)]
            )
            ->selectRaw(
                'COALESCE(SUM(duration_seconds) FILTER (WHERE started_at >= ? AND started_at < ?), 0) AS last_week_seconds',
                [$this->utc($lastWeekStart), $this->utc($thisWeekStart)]
            )
            ->selectRaw('MAX(started_at) AS last_opened_at')
            ->toBase()
            ->first();

        $thisWeek = (int) $row->this_week_seconds;
        $lastWeek = (int) $row->last_week_seconds;

        return [
            'total_seconds' => (int) $row->total_seconds,
            'total_hours' => self::hours((int) $row->total_seconds),
            'this_week_seconds' => $thisWeek,
            'last_week_seconds' => $lastWeek,
            'week_delta_percent' => $this->deltaPercent($thisWeek, $lastWeek),
            'last_session' => $this->lastSession($user, $gameId),
            'last_opened_at' => $this->toLocal($row->last_opened_at, $tz),
            'total_sessions' => (int) $row->total_sessions,
            'avg_session_seconds' => (int) $row->avg_session_seconds,
        ];
    }

    /**
     * Most recently finished session, with its game.
     *
     * @return array{game: array, duration_seconds: int, started_at: CarbonImmutable, ended_at: CarbonImmutable}|null
     */
    public function lastSession(User $user, ?int $gameId = null): ?array
    {
        $session = $this->sessions($user, $gameId)
            ->with('game')
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->first();

        if (! $session) {
            return null;
        }

        $tz = $user->preferredTimezone();

        return [
            'game' => $this->gameSummary($session->game),
            'duration_seconds' => $session->duration_seconds,
            'started_at' => CarbonImmutable::instance($session->started_at)->setTimezone($tz),
            'ended_at' => CarbonImmutable::instance($session->ended_at)->setTimezone($tz),
        ];
    }

    /* ---------------------------------------------------------------------
     | Chart datasets
     * --------------------------------------------------------------------- */

    /**
     * Zero-filled playtime series centred on today (local): about half the window is before today and half after,
     * so today sits in the middle rather than at the right edge (7d = 3 days either side).
     * 7d / 30d / 90d are daily buckets; 1y is 52 weekly buckets (Monday starts). `today_bucket` is the bucket
     * that contains today.
     *
     * Each point also carries a per-game split (`by_game`), and `games` lists every game that appears in the
     * window (most played first) so charts can stack and colour bars per game.
     *
     * @return array{range: string, granularity: string, today_bucket: string, labels: list<string>, points: list<array{bucket: string, label: string, seconds: int, hours: float, by_game: list<array{game_id: int, seconds: int, hours: float}>}>, games: list<array{game_id: int, slug: string, title: string, seconds: int, hours: float}>}
     */
    public function playtimeSeries(User $user, string $range = '30d', ?int $gameId = null): array
    {
        if (! in_array($range, self::RANGES, true)) {
            throw new InvalidArgumentException("Unknown range [{$range}].");
        }

        $today = CarbonImmutable::now($user->preferredTimezone())->startOfDay();

        [$unit, $from, $labelFormat] = match ($range) {
            '7d' => ['day', $today->subDays(3), 'D j'],
            '30d' => ['day', $today->subDays(14), 'M j'],
            '90d' => ['day', $today->subDays(44), 'M j'],
            '1y' => ['week', $today->startOfWeek(CarbonInterface::MONDAY)->subWeeks(26), 'M j'],
        };

        $to = match ($range) {
            '7d' => $today->addDays(3),
            '30d' => $today->addDays(15),
            '90d' => $today->addDays(45),
            '1y' => $today->startOfWeek(CarbonInterface::MONDAY)->addWeeks(25),
        };
        $points = $this->bucketSeries($user, $unit, $from, $to, $gameId, $labelFormat);

        return [
            'range' => $range,
            'granularity' => $unit,
            'today_bucket' => ($unit === 'week' ? $today->startOfWeek(CarbonInterface::MONDAY) : $today)->toDateString(),
            'labels' => array_column($points, 'label'),
            'points' => $points,
            'games' => $this->seriesGames($points),
        ];
    }

    /**
     * Games present in a series, most played first.
     *
     * @param  list<array{by_game: list<array{game_id: int, seconds: int}>}>  $points
     * @return list<array{game_id: int, slug: string, title: string, seconds: int, hours: float}>
     */
    private function seriesGames(array $points): array
    {
        $totals = [];
        foreach ($points as $point) {
            foreach ($point['by_game'] as $row) {
                $totals[$row['game_id']] = ($totals[$row['game_id']] ?? 0) + $row['seconds'];
            }
        }

        if ($totals === []) {
            return [];
        }

        arsort($totals);
        $games = Game::query()->whereIn('id', array_keys($totals))->get()->keyBy('id');

        return array_values(array_map(fn (int $id, int $seconds) => [
            'game_id' => $id,
            'slug' => $games[$id]->slug ?? '',
            'title' => $games[$id]->title ?? 'Unknown',
            'seconds' => $seconds,
            'hours' => self::hours($seconds),
        ], array_keys($totals), $totals));
    }

    /**
     * Top games by playtime with their share of the user's playtime in the same window.
     * Window bounds are optional local datetimes (inclusive start, exclusive end).
     *
     * @return list<array{game_id: int, slug: string, title: string, cover_url: ?string, hero_url: ?string, seconds: int, hours: float, sessions: int, share_percent: float}>
     */
    public function topGames(User $user, int $limit = 10, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        [$where, $bindings] = $this->windowClause($user, null, $from, $to);
        $bindings[] = max(1, $limit);

        $rows = DB::select(<<<SQL
            SELECT g.id AS game_id, g.slug, g.title, g.cover_url, g.hero_url,
                   SUM(gs.duration_seconds) AS seconds,
                   COUNT(*) AS sessions,
                   SUM(SUM(gs.duration_seconds)) OVER () AS window_total
            FROM game_sessions gs
            JOIN games g ON g.id = gs.game_id
            WHERE {$where}
            GROUP BY g.id
            ORDER BY seconds DESC, g.title ASC
            LIMIT ?
        SQL, $bindings);

        return array_map(fn ($r) => [
            'game_id' => (int) $r->game_id,
            'slug' => $r->slug,
            'title' => $r->title,
            'cover_url' => $r->cover_url,
            'hero_url' => $r->hero_url,
            'seconds' => (int) $r->seconds,
            'hours' => self::hours((int) $r->seconds),
            'sessions' => (int) $r->sessions,
            'share_percent' => self::percent((int) $r->seconds, (int) $r->window_total),
        ], $rows);
    }

    /**
     * Every game played in the window, most played first, with its share of the window's playtime and
     * the date the user first ever played it. Used by the recap card's game strip and the yearly banner.
     *
     * @return list<array{game_id: int, slug: string, title: string, url: string, cover_art_url: ?string, seconds: int, hours: float, sessions: int, share_percent: float, first_played_at: ?CarbonImmutable, first_played_label: ?string}>
     */
    public function playedGames(User $user, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $tz = $user->preferredTimezone();
        [$where, $bindings] = $this->windowClause($user, null, $from, $to);

        $rows = DB::select(<<<SQL
            SELECT g.id AS game_id, g.slug, g.title, g.cover_url, g.hero_url,
                   SUM(gs.duration_seconds) AS seconds,
                   COUNT(*) AS sessions,
                   SUM(SUM(gs.duration_seconds)) OVER () AS window_total,
                   (SELECT MIN(f.started_at) FROM game_sessions f WHERE f.user_id = gs.user_id AND f.game_id = g.id) AS first_played_at
            FROM game_sessions gs
            JOIN games g ON g.id = gs.game_id
            WHERE {$where}
            GROUP BY g.id, gs.user_id
            ORDER BY seconds DESC, g.title ASC
        SQL, $bindings);

        return array_map(function ($r) use ($tz) {
            $first = $this->toLocal($r->first_played_at, $tz);
            $game = ['slug' => $r->slug, 'cover_url' => $r->cover_url];

            return [
                'game_id' => (int) $r->game_id,
                'slug' => $r->slug,
                'title' => $r->title,
                'url' => route('games.show', $r->slug, false),
                'cover_art_url' => $this->artUrl($game, 'cover'),
                'seconds' => (int) $r->seconds,
                'hours' => self::hours((int) $r->seconds),
                'sessions' => (int) $r->sessions,
                'share_percent' => self::percent((int) $r->seconds, (int) $r->window_total),
                'first_played_at' => $first,
                'first_played_label' => $first?->format('M j, Y'),
            ];
        }, $rows);
    }

    /**
     * One row per game the user has played, most played first: the data behind the library cover grid.
     *
     * @return list<array{game: array, total_seconds: int, total_hours: float, this_week_seconds: int, sessions_count: int, last_session_seconds: int, last_opened_at: CarbonImmutable}>
     */
    public function library(User $user): array
    {
        $tz = $user->preferredTimezone();
        $weekStart = CarbonImmutable::now($tz)->startOfWeek(CarbonInterface::MONDAY);

        $rows = DB::select(<<<'SQL'
            SELECT g.id, g.slug, g.title, g.executable_name, g.cover_url, g.hero_url,
                   SUM(gs.duration_seconds) AS total_seconds,
                   COUNT(*) AS sessions_count,
                   COALESCE(SUM(gs.duration_seconds) FILTER (WHERE gs.started_at >= ?), 0) AS this_week_seconds,
                   (ARRAY_AGG(gs.duration_seconds ORDER BY gs.ended_at DESC, gs.id DESC))[1] AS last_session_seconds,
                   MAX(gs.started_at) AS last_opened_at
            FROM game_sessions gs
            JOIN games g ON g.id = gs.game_id
            WHERE gs.user_id = ?
            GROUP BY g.id
            ORDER BY total_seconds DESC, g.title ASC
        SQL, [$this->utc($weekStart), $user->id]);

        return array_map(fn ($r) => [
            'game' => [
                'id' => (int) $r->id,
                'slug' => $r->slug,
                'title' => $r->title,
                'executable_name' => $r->executable_name,
                'cover_url' => $r->cover_url,
                'hero_url' => $r->hero_url,
            ],
            'total_seconds' => (int) $r->total_seconds,
            'total_hours' => self::hours((int) $r->total_seconds),
            'this_week_seconds' => (int) $r->this_week_seconds,
            'sessions_count' => (int) $r->sessions_count,
            'last_session_seconds' => (int) $r->last_session_seconds,
            'last_opened_at' => $this->toLocal($r->last_opened_at, $tz),
        ], $rows);
    }

    /* ---------------------------------------------------------------------
     | On-demand reports
     * --------------------------------------------------------------------- */

    /**
     * Compile a report for an optional local date range (inclusive dates, Y-m-d) and/or game.
     * Session rows are included only when $withSessions is true; for large CSV exports
     * stream reportSessionsQuery() instead.
     *
     * @return array{filters: array, summary: array, games: list<array>, daily: list<array>, sessions?: list<array>}
     */
    public function compileReport(User $user, ?string $fromDate = null, ?string $toDate = null, ?int $gameId = null, bool $withSessions = true): array
    {
        $tz = $user->preferredTimezone();
        [$from, $to] = $this->dateRange($tz, $fromDate, $toDate);
        [$where, $bindings] = $this->windowClause($user, $gameId, $from, $to);
        $local = $this->localExpr($user);

        $summary = DB::selectOne(<<<SQL
            SELECT COALESCE(SUM(gs.duration_seconds), 0) AS total_seconds,
                   COUNT(*) AS sessions,
                   COALESCE(ROUND(AVG(gs.duration_seconds)), 0) AS avg_session_seconds,
                   COALESCE(MAX(gs.duration_seconds), 0) AS longest_session_seconds,
                   COUNT(DISTINCT ({$local})::date) AS days_played,
                   COUNT(DISTINCT gs.game_id) AS games_played,
                   MIN(gs.started_at) AS first_session_at,
                   MAX(gs.started_at) AS last_session_at
            FROM game_sessions gs
            WHERE {$where}
        SQL, $bindings);

        $total = (int) $summary->total_seconds;

        $games = DB::select(<<<SQL
            SELECT g.id AS game_id, g.slug, g.title, g.cover_url,
                   SUM(gs.duration_seconds) AS seconds, COUNT(*) AS sessions,
                   ROUND(AVG(gs.duration_seconds)) AS avg_session_seconds
            FROM game_sessions gs
            JOIN games g ON g.id = gs.game_id
            WHERE {$where}
            GROUP BY g.id
            ORDER BY seconds DESC
        SQL, $bindings);

        $firstAt = $this->toLocal($summary->first_session_at, $tz);
        $lastAt = $this->toLocal($summary->last_session_at, $tz);
        $seriesFrom = $from ?? $firstAt?->startOfDay();
        $seriesTo = $to?->subDay() ?? $lastAt?->startOfDay();

        $report = [
            'filters' => [
                'from' => $from?->toDateString(),
                'to' => $to?->subDay()->toDateString(),
                'game' => $gameId ? $this->gameSummary(Game::find($gameId)) : null,
                'timezone' => $tz,
                'generated_at' => CarbonImmutable::now($tz),
            ],
            'summary' => [
                'total_seconds' => $total,
                'total_hours' => self::hours($total),
                'sessions' => (int) $summary->sessions,
                'avg_session_seconds' => (int) $summary->avg_session_seconds,
                'longest_session_seconds' => (int) $summary->longest_session_seconds,
                'days_played' => (int) $summary->days_played,
                'games_played' => (int) $summary->games_played,
                'first_session_at' => $firstAt,
                'last_session_at' => $lastAt,
            ],
            'games' => array_map(fn ($r) => [
                'game_id' => (int) $r->game_id,
                'slug' => $r->slug,
                'title' => $r->title,
                'cover_url' => $r->cover_url,
                'seconds' => (int) $r->seconds,
                'hours' => self::hours((int) $r->seconds),
                'sessions' => (int) $r->sessions,
                'avg_session_seconds' => (int) $r->avg_session_seconds,
                'share_percent' => self::percent((int) $r->seconds, $total),
            ], $games),
            'daily' => ($seriesFrom && $seriesTo && $seriesFrom->lte($seriesTo) && $seriesFrom->diffInDays($seriesTo) <= 3660)
                ? array_map(fn (array $p) => Arr::except($p, 'by_game'), $this->bucketSeries($user, 'day', $seriesFrom, $seriesTo, $gameId, 'Y-m-d'))
                : [],
        ];

        if ($withSessions) {
            $report['sessions'] = $this->reportSessionsQuery($user, $fromDate, $toDate, $gameId)
                ->get()
                ->map(fn (GameSession $s) => $this->sessionRow($s, $tz))
                ->all();
        }

        return $report;
    }

    /**
     * Sessions matching report filters, newest first, with the game eager loaded.
     * Use ->lazy() / ->cursor() to stream large exports, or ->paginate() for tables.
     *
     * @return Builder<GameSession>
     */
    public function reportSessionsQuery(User $user, ?string $fromDate = null, ?string $toDate = null, ?int $gameId = null): Builder
    {
        [$from, $to] = $this->dateRange($user->preferredTimezone(), $fromDate, $toDate);

        return $this->sessions($user, $gameId)
            ->with('game:id,slug,title,executable_name')
            ->when($from, fn (Builder $q) => $q->where('started_at', '>=', $this->utc($from)))
            ->when($to, fn (Builder $q) => $q->where('started_at', '<', $this->utc($to)))
            ->orderByDesc('started_at')
            ->orderByDesc('id');
    }

    /**
     * One flat, export-friendly row per session (dates in the user's timezone).
     *
     * @return array{session_uuid: string, game: string, game_slug: string, executable: string, date: string, started_at: string, ended_at: string, duration_seconds: int, duration: string}
     */
    public function sessionRow(GameSession $session, ?string $tz = null): array
    {
        $tz ??= $session->user?->preferredTimezone() ?? 'UTC';
        $start = CarbonImmutable::instance($session->started_at)->setTimezone($tz);
        $end = CarbonImmutable::instance($session->ended_at)->setTimezone($tz);

        return [
            'session_uuid' => $session->session_uuid,
            'game' => $session->game?->title ?? '',
            'game_slug' => $session->game?->slug ?? '',
            'executable' => $session->game?->executable_name ?? '',
            'date' => $start->toDateString(),
            'started_at' => $start->toIso8601String(),
            'ended_at' => $end->toIso8601String(),
            'duration_seconds' => $session->duration_seconds,
            'duration' => self::formatDuration($session->duration_seconds),
        ];
    }

    /* ---------------------------------------------------------------------
     | Steam Replay style recap
     * --------------------------------------------------------------------- */

    /**
     * Recap metrics for the current week, month, year, or all time, for one game or all games.
     *
     * share_of_total_percent:
     *  - single game: the game's share of all of the user's playtime in the same period
     *    (for "all" that is its share of all-time hours). share_basis = "period".
     *  - all games: the period's share of a wider window. Week and month are measured against
     *    the current year (share_basis = "year"), year against all time ("all_time"),
     *    and all time is 100 ("all_time").
     *
     * distribution_series buckets: week = 7 days (Mon..Sun), month = each day of the month,
     * year = 12 months of the year, all = 12 calendar months summed across all years.
     *
     * @return array<string, mixed>
     */
    public function compileRecap(User $user, string $period, ?int $gameId = null, ?CarbonInterface $now = null): array
    {
        if (! in_array($period, self::PERIODS, true)) {
            throw new InvalidArgumentException("Unknown period [{$period}].");
        }

        $tz = $user->preferredTimezone();
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone($tz);
        [$from, $to, $periodLabel] = $this->periodWindow($period, $now);
        $game = $gameId ? Game::find($gameId) : null;

        $scopeSeconds = $this->sumSeconds($user, $gameId, $from, $to);

        if ($gameId !== null) {
            $basisSeconds = $this->sumSeconds($user, null, $from, $to);
            $shareBasis = 'period';
        } elseif ($period === 'week' || $period === 'month') {
            $basisSeconds = $this->sumSeconds($user, null, $now->startOfYear(), $now->startOfYear()->addYear());
            $shareBasis = 'year';
        } else {
            $basisSeconds = $this->sumSeconds($user, null, null, null);
            $shareBasis = 'all_time';
        }

        [$where, $bindings] = $this->windowClause($user, $gameId, $from, $to);
        $counts = DB::selectOne("SELECT COUNT(*) AS sessions FROM game_sessions gs WHERE {$where}", $bindings);

        $firstPlayed = $this->toLocal(
            $this->sessions($user, $gameId)->min('started_at'),
            $tz
        );

        $topGames = $gameId === null ? $this->topGames($user, 5, $from, $to) : [];
        $topGames = array_map(fn (array $g) => $g + ['cover_art_url' => $this->artUrl($g, 'cover')], $topGames);
        $hero = $game?->hero_url ?? ($topGames[0]['hero_url'] ?? null);

        $gamesPlayed = (int) DB::selectOne("SELECT COUNT(DISTINCT gs.game_id) AS n FROM game_sessions gs WHERE {$where}", $bindings)->n;
        $newGames = $this->newGamesCount($user, $gameId, $from, $to);
        $collage = $gameId === null ? $this->collageCovers($user, $from, $to) : [];

        $distribution = $this->distribution($user, $period, $gameId, $from, $to, $now);

        return [
            'period' => $period,
            'period_label' => $periodLabel,
            'from' => $from,
            'to' => $to?->subSecond(),
            'timezone' => $tz,
            'scope' => $gameId === null ? 'all_games' : 'game',
            'game' => $game ? $this->gameSummary($game) : null,
            'hero_url' => $hero,
            'cover_url' => $game?->cover_url ?? ($topGames[0]['cover_url'] ?? null),
            'total_seconds' => $scopeSeconds,
            'total_hours' => self::hours($scopeSeconds),
            'playtime_label' => self::formatDuration($scopeSeconds),
            'share_of_total_percent' => $shareBasis === 'all_time' && $period === 'all' && $gameId === null
                ? ($scopeSeconds > 0 ? 100.0 : 0.0)
                : self::percent($scopeSeconds, $basisSeconds),
            'share_basis' => $shareBasis,
            'sessions_played' => (int) $counts->sessions,
            'longest_day_streak' => $this->longestDayStreak($user, $gameId, $from, $to),
            'first_played_at' => $firstPlayed,
            'first_played_label' => $this->firstPlayedLabel($firstPlayed, $period, $from),
            'distribution_series' => $distribution,
            'playtime_axis' => self::playtimeAxis(max(array_column($distribution, 'seconds'))),
            'top_games' => $topGames,
            'user_name' => $user->name,
            'games_played' => $gamesPlayed,
            'new_games' => $newGames,
            'collage' => $collage,
            'games' => $gameId === null ? $this->playedGames($user, $from, $to) : [],
            'hero_art_url' => $this->artUrl($game ?? ($topGames[0] ?? null), 'hero'),
            'cover_art_url' => $this->artUrl($game ?? ($topGames[0] ?? null), 'cover'),
        ];
    }

    /**
     * Same-origin URL that proxies a game's stored artwork, so html-to-image can read the pixels
     * (SteamGridDB's CDN does not send CORS headers). Null when the game has no such artwork.
     *
     * @param  Game|array<string, mixed>|null  $game
     */
    public function artUrl(Game|array|null $game, string $type): ?string
    {
        if ($game === null) {
            return null;
        }

        $slug = $game instanceof Game ? $game->slug : ($game['slug'] ?? null);
        $url = $game instanceof Game ? $game->{$type.'_url'} : ($game[$type.'_url'] ?? null);

        return $slug && $url ? route('art', ['game' => $slug, 'type' => $type], false) : null;
    }

    /**
     * Games whose first ever session falls inside the window (all of them when there is no window).
     */
    private function newGamesCount(User $user, ?int $gameId, ?CarbonInterface $from, ?CarbonInterface $to): int
    {
        $sql = 'SELECT COUNT(*) AS n FROM (SELECT gs.game_id, MIN(gs.started_at) AS first_at FROM game_sessions gs WHERE gs.user_id = ?';
        $bindings = [$user->id];

        if ($gameId !== null) {
            $sql .= ' AND gs.game_id = ?';
            $bindings[] = $gameId;
        }

        $sql .= ' GROUP BY gs.game_id) firsts WHERE 1 = 1';

        if ($from !== null) {
            $sql .= ' AND first_at >= ?';
            $bindings[] = $this->utc($from);
        }

        if ($to !== null) {
            $sql .= ' AND first_at < ?';
            $bindings[] = $this->utc($to);
        }

        return (int) DB::selectOne($sql, $bindings)->n;
    }

    /**
     * Cover art of the games played in the window, most played first, for the recap's background collage.
     *
     * @return list<array{game_id: int, art_url: string}>
     */
    private function collageCovers(User $user, ?CarbonInterface $from, ?CarbonInterface $to, int $limit = 12): array
    {
        $covers = [];

        foreach ($this->topGames($user, 40, $from, $to) as $g) {
            if ($art = $this->artUrl($g, 'cover')) {
                $covers[] = ['game_id' => $g['game_id'], 'art_url' => $art];
            }

            if (count($covers) >= $limit) {
                break;
            }
        }

        return $covers;
    }

    /**
     * Longest run of consecutive local calendar days with at least one session.
     * Classic gaps-and-islands: date minus its row number is constant within a run.
     */
    public function longestDayStreak(User $user, ?int $gameId = null, ?CarbonInterface $from = null, ?CarbonInterface $to = null): int
    {
        [$where, $bindings] = $this->windowClause($user, $gameId, $from, $to);
        $local = $this->localExpr($user);

        $row = DB::selectOne(<<<SQL
            WITH days AS (
                SELECT DISTINCT ({$local})::date AS d
                FROM game_sessions gs
                WHERE {$where}
            ),
            islands AS (
                SELECT d - (ROW_NUMBER() OVER (ORDER BY d))::int AS grp
                FROM days
            )
            SELECT COALESCE(MAX(run), 0) AS streak
            FROM (SELECT COUNT(*) AS run FROM islands GROUP BY grp) runs
        SQL, $bindings);

        return (int) $row->streak;
    }

    /* ---------------------------------------------------------------------
     | Formatting helpers (static so Blade can call them directly)
     * --------------------------------------------------------------------- */

    public static function hours(int $seconds): float
    {
        return round($seconds / 3600, 1);
    }

    public static function percent(int|float $part, int|float $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    /**
     * 0 -> "0m", 59 -> "<1m", 5400 -> "1h 30m", 90061 -> "25h 1m".
     */
    public static function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0m';
        }

        if ($seconds < 60) {
            return '<1m';
        }

        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);

        return $h > 0 ? "{$h}h {$m}m" : "{$m}m";
    }

    /**
     * Five evenly spaced chart ticks from zero to a round playtime at or above $maxSeconds.
     *
     * @return list<array{seconds: int, label: string}>
     */
    public static function playtimeAxis(int $maxSeconds): array
    {
        // Round steps between ticks, in minutes. Above the last one, steps are multiples of 50 hours.
        $steps = [5, 10, 15, 30, 60, 120, 180, 300, 600, 900, 1200, 1500, 3000];
        $needed = $maxSeconds / 4 / 60;
        $step = array_find($steps, fn (int $minutes) => $minutes >= $needed) ?? (int) ceil($needed / 3000) * 3000;

        return array_map(function (int $i) use ($step) {
            $minutes = $step * $i;
            $label = $minutes % 60 === 0 ? intdiv($minutes, 60).'h' : self::formatDuration($minutes * 60);

            return ['seconds' => $minutes * 60, 'label' => $label];
        }, range(0, 4));
    }

    /**
     * @return array{id: int, slug: string, title: string, executable_name: string, cover_url: ?string, hero_url: ?string}|null
     */
    public function gameSummary(?Game $game): ?array
    {
        return $game ? [
            'id' => $game->id,
            'slug' => $game->slug,
            'title' => $game->title,
            'executable_name' => $game->executable_name,
            'cover_url' => $game->cover_url,
            'hero_url' => $game->hero_url,
        ] : null;
    }

    /* ---------------------------------------------------------------------
     | Internals
     * --------------------------------------------------------------------- */

    /**
     * @return Builder<GameSession>
     */
    private function sessions(User $user, ?int $gameId = null): Builder
    {
        return GameSession::query()
            ->ownedBy($user)
            ->when($gameId !== null, fn (Builder $q) => $q->where('game_id', $gameId));
    }

    /**
     * Raw WHERE clause on alias gs for user, optional game and optional local window.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function windowClause(User $user, ?int $gameId = null, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $sql = ['gs.user_id = ?'];
        $bindings = [$user->id];

        if ($gameId !== null) {
            $sql[] = 'gs.game_id = ?';
            $bindings[] = $gameId;
        }

        if ($from !== null) {
            $sql[] = 'gs.started_at >= ?';
            $bindings[] = $this->utc($from);
        }

        if ($to !== null) {
            $sql[] = 'gs.started_at < ?';
            $bindings[] = $this->utc($to);
        }

        return [implode(' AND ', $sql), $bindings];
    }

    /**
     * SQL expression for gs.started_at as a local wall-clock timestamp. The timezone is a
     * validated IANA identifier, quoted as a literal so it can appear in several CTEs.
     */
    private function localExpr(User $user): string
    {
        $tz = DB::connection()->getPdo()->quote($user->preferredTimezone());

        return "(gs.started_at AT TIME ZONE 'UTC' AT TIME ZONE {$tz})";
    }

    private function sumSeconds(User $user, ?int $gameId, ?CarbonInterface $from, ?CarbonInterface $to): int
    {
        [$where, $bindings] = $this->windowClause($user, $gameId, $from, $to);

        return (int) DB::selectOne(
            "SELECT COALESCE(SUM(gs.duration_seconds), 0) AS s FROM game_sessions gs WHERE {$where}",
            $bindings
        )->s;
    }

    /**
     * Zero-filled day or week buckets from $from to $to (both local, inclusive bucket starts).
     *
     * @return list<array{bucket: string, label: string, seconds: int, hours: float, by_game: list<array{game_id: int, seconds: int, hours: float}>}>
     */
    private function bucketSeries(User $user, string $unit, CarbonInterface $from, CarbonInterface $to, ?int $gameId, string $labelFormat): array
    {
        $unit = $unit === 'week' ? 'week' : 'day';
        $windowEnd = CarbonImmutable::instance($to)->add(1, $unit);
        [$where, $bindings] = $this->windowClause($user, $gameId, $from, $windowEnd);
        $local = $this->localExpr($user);

        $rows = DB::select(<<<SQL
            WITH buckets AS (
                SELECT generate_series(?::date, ?::date, interval '1 {$unit}')::date AS bucket
            ),
            totals AS (
                SELECT date_trunc('{$unit}', {$local})::date AS bucket,
                       SUM(gs.duration_seconds) AS seconds
                FROM game_sessions gs
                WHERE {$where}
                GROUP BY 1
            )
            SELECT buckets.bucket, COALESCE(totals.seconds, 0) AS seconds
            FROM buckets
            LEFT JOIN totals ON totals.bucket = buckets.bucket
            ORDER BY buckets.bucket
        SQL, [$from->toDateString(), $to->toDateString(), ...$bindings]);

        $perGame = DB::select(<<<SQL
            SELECT date_trunc('{$unit}', {$local})::date AS bucket,
                   gs.game_id,
                   SUM(gs.duration_seconds) AS seconds
            FROM game_sessions gs
            WHERE {$where}
            GROUP BY 1, 2
            ORDER BY 1, 3 DESC
        SQL, $bindings);

        $split = [];
        foreach ($perGame as $r) {
            $split[$r->bucket][] = [
                'game_id' => (int) $r->game_id,
                'seconds' => (int) $r->seconds,
                'hours' => self::hours((int) $r->seconds),
            ];
        }

        return array_map(function ($r) use ($labelFormat, $split) {
            $date = CarbonImmutable::parse($r->bucket);

            return [
                'bucket' => $date->toDateString(),
                'label' => $date->format($labelFormat),
                'seconds' => (int) $r->seconds,
                'hours' => self::hours((int) $r->seconds),
                'by_game' => $split[$r->bucket] ?? [],
            ];
        }, $rows);
    }

    /**
     * @return list<array{index: int, label: string, seconds: int, hours: float, percent: float, is_peak: bool}>
     */
    private function distribution(User $user, string $period, ?int $gameId, ?CarbonInterface $from, ?CarbonInterface $to, CarbonImmutable $now): array
    {
        [$field, $labels] = match ($period) {
            'week' => ['ISODOW', ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']],
            'month' => ['DAY', array_map('strval', range(1, $now->daysInMonth))],
            'year', 'all' => ['MONTH', ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']],
        };

        [$where, $bindings] = $this->windowClause($user, $gameId, $from, $to);
        $local = $this->localExpr($user);

        $rows = DB::select(<<<SQL
            SELECT EXTRACT({$field} FROM {$local})::int AS idx, SUM(gs.duration_seconds) AS seconds
            FROM game_sessions gs
            WHERE {$where}
            GROUP BY 1
        SQL, $bindings);

        $byIndex = [];
        foreach ($rows as $r) {
            $byIndex[(int) $r->idx] = (int) $r->seconds;
        }

        $total = array_sum($byIndex);
        $peak = $total > 0 ? array_search(max($byIndex), $byIndex, true) : null;

        $series = [];
        foreach ($labels as $i => $label) {
            $index = $i + 1;
            $seconds = $byIndex[$index] ?? 0;
            $series[] = [
                'index' => $index,
                'label' => $label,
                'seconds' => $seconds,
                'hours' => self::hours($seconds),
                'percent' => self::percent($seconds, $total),
                'is_peak' => $peak === $index,
            ];
        }

        return $series;
    }

    /**
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable, 2: string}
     */
    private function periodWindow(string $period, CarbonImmutable $now): array
    {
        return match ($period) {
            'week' => [
                $start = $now->startOfWeek(CarbonInterface::MONDAY),
                $start->addWeek(),
                'Week of '.$start->format('M j, Y'),
            ],
            'month' => [$start = $now->startOfMonth(), $start->addMonth(), $start->format('F Y')],
            'year' => [$start = $now->startOfYear(), $start->addYear(), $start->format('Y')],
            'all' => [null, null, 'All time'],
        };
    }

    private function firstPlayedLabel(?CarbonImmutable $first, string $period, ?CarbonInterface $from): ?string
    {
        if ($first === null) {
            return null;
        }

        if ($period !== 'all' && $from !== null && $first->gte($from)) {
            return "Started this {$period}";
        }

        return 'First played in '.$first->format('F Y');
    }

    /**
     * Inclusive local Y-m-d dates to a [start, exclusive end) pair of local datetimes.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function dateRange(string $tz, ?string $fromDate, ?string $toDate): array
    {
        $from = $fromDate ? CarbonImmutable::parse($fromDate, $tz)->startOfDay() : null;
        $to = $toDate ? CarbonImmutable::parse($toDate, $tz)->startOfDay()->addDay() : null;

        return [$from, $to];
    }

    private function deltaPercent(int $current, int $previous): ?float
    {
        if ($previous === 0) {
            return $current === 0 ? 0.0 : null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    private function utc(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s');
    }

    private function toLocal(mixed $utcValue, string $tz): ?CarbonImmutable
    {
        if ($utcValue === null) {
            return null;
        }

        return ($utcValue instanceof CarbonInterface
            ? CarbonImmutable::instance($utcValue)
            : CarbonImmutable::parse((string) $utcValue, 'UTC'))->setTimezone($tz);
    }
}
