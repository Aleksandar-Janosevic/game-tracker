<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use App\Services\StatsCompilerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StatsCompilerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Game $hades;

    private Game $celeste;

    private StatsCompilerService $stats;

    protected function setUp(): void
    {
        parent::setUp();

        // Thursday 17 Dec 2026, 12:00 in Belgrade (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-17 11:00:00', 'UTC'));

        $this->stats = app(StatsCompilerService::class);
        $this->user = User::factory()->create(['timezone' => 'Europe/Belgrade']);
        $this->hades = Game::factory()->create(['title' => 'Hades', 'slug' => 'hades', 'hero_url' => 'https://cdn/h.png', 'cover_url' => 'https://cdn/c.png']);
        $this->celeste = Game::factory()->create(['title' => 'Celeste', 'slug' => 'celeste']);

        $s = fn (Game $g, string $utc, int $secs) => GameSession::factory()->for($this->user)->for($g)->at($utc, $secs)->create();

        // Last week (Mon 7 to Sun 13 Dec): 2h of Hades.
        $s($this->hades, '2026-12-08 18:00:00', 7200);
        // This week: Mon 14, Tue 15, Wed 16 consecutive days.
        $s($this->hades, '2026-12-14 18:00:00', 3600);
        $s($this->celeste, '2026-12-15 18:00:00', 1800);
        // 22:30 Belgrade on Wed 16 to 00:30 Thu 17: crosses local midnight.
        $s($this->hades, '2026-12-16 21:30:00', 7200);
        // June 2026, earliest session.
        $s($this->celeste, '2026-06-03 10:00:00', 600);

        // Another user's data must never leak in.
        GameSession::factory()->for(User::factory())->for($this->hades)->at('2026-12-15 10:00:00', 99999)->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_global_kpis(): void
    {
        $k = $this->stats->kpis($this->user);

        $this->assertSame(7200 + 3600 + 1800 + 7200 + 600, $k['total_seconds']);
        $this->assertSame(5, $k['total_sessions']);
        $this->assertSame(3600 + 1800 + 7200, $k['this_week_seconds']);
        $this->assertSame(7200, $k['last_week_seconds']);
        $this->assertSame(75.0, $k['week_delta_percent']);
        $this->assertSame('hades', $k['last_session']['game']['slug']);
        $this->assertSame(7200, $k['last_session']['duration_seconds']);
        $this->assertSame('2026-12-16 22:30', $k['last_opened_at']->format('Y-m-d H:i'));
        $this->assertSame((int) round(20400 / 5), $k['avg_session_seconds']);
    }

    public function test_per_game_kpis(): void
    {
        $k = $this->stats->kpis($this->user, $this->celeste->id);

        $this->assertSame(2400, $k['total_seconds']);
        $this->assertSame(1800, $k['this_week_seconds']);
        $this->assertNull($k['week_delta_percent']);
    }

    public function test_daily_series_is_zero_filled_in_local_time(): void
    {
        $series = $this->stats->playtimeSeries($this->user, '7d');

        $this->assertSame('day', $series['granularity']);
        $this->assertCount(7, $series['points']);
        $this->assertSame('2026-12-14', $series['points'][0]['bucket']);
        $this->assertSame('2026-12-20', end($series['points'])['bucket']);
        $this->assertSame('2026-12-17', $series['today_bucket']);
        $this->assertSame('2026-12-17', $series['points'][3]['bucket']); // today sits in the middle
        $byDay = array_column($series['points'], 'seconds', 'bucket');
        $this->assertSame(0, $byDay['2026-12-18']);
        $this->assertSame(3600, $byDay['2026-12-14']);
        $this->assertSame(7200, $byDay['2026-12-16']);
        $this->assertSame(0, $byDay['2026-12-17']);
        $this->assertSame(0, $byDay['2026-12-19']); // future days are zero-filled
    }

    public function test_series_breaks_each_bucket_down_by_game(): void
    {
        $series = $this->stats->playtimeSeries($this->user, '30d');

        $this->assertNotEmpty($series['games']);
        $this->assertSame(
            array_sum(array_column($series['games'], 'seconds')),
            array_sum(array_column($series['points'], 'seconds'))
        );

        foreach ($series['points'] as $point) {
            $this->assertSame($point['seconds'], array_sum(array_column($point['by_game'], 'seconds')));
        }

        $this->assertSame(
            collect($series['games'])->sortByDesc('seconds')->pluck('game_id')->values()->all(),
            array_column($series['games'], 'game_id'),
        );
    }

    public function test_weekly_series_for_a_year(): void
    {
        $series = $this->stats->playtimeSeries($this->user, '1y');

        $this->assertSame('week', $series['granularity']);
        $this->assertCount(52, $series['points']);
        $this->assertSame('2026-12-14', $series['today_bucket']);
        $this->assertSame('2026-12-14', $series['points'][26]['bucket']); // this week is the middle bucket
        $this->assertSame(12600, $series['points'][26]['seconds']);
    }

    public function test_library_is_sorted_by_total_playtime_not_recency(): void
    {
        $old = Game::factory()->create(['title' => 'Aaa Old Favourite', 'slug' => 'old']);
        GameSession::factory()->for($this->user)->for($old)->at('2025-01-05 10:00:00', 999999)->create();

        $slugs = array_column(array_column($this->stats->library($this->user), 'game'), 'slug');

        $this->assertSame('old', $slugs[0]);
        $seconds = array_column($this->stats->library($this->user), 'total_seconds');
        $sorted = $seconds;
        rsort($sorted);
        $this->assertSame($sorted, $seconds);
    }

    public function test_top_games_and_library(): void
    {
        $top = $this->stats->topGames($this->user, 10);

        $this->assertSame(['hades', 'celeste'], array_column($top, 'slug'));
        $this->assertSame(88.2, $top[0]['share_percent']);

        $library = $this->stats->library($this->user);
        $this->assertSame('hades', $library[0]['game']['slug']);
        $this->assertSame(10800, $library[0]['this_week_seconds']);
        $this->assertSame(7200, $library[0]['last_session_seconds']);
        $this->assertSame(2, $library[1]['sessions_count']);
    }

    public function test_longest_day_streak(): void
    {
        $this->assertSame(3, $this->stats->longestDayStreak($this->user));
        $this->assertSame(1, $this->stats->longestDayStreak($this->user, $this->celeste->id));
    }

    public function test_year_recap_for_all_games(): void
    {
        $r = $this->stats->compileRecap($this->user, 'year');

        $this->assertSame('2026', $r['period_label']);
        $this->assertSame(5, $r['sessions_played']);
        $this->assertSame(3, $r['longest_day_streak']);
        $this->assertSame(100.0, $r['share_of_total_percent']);
        $this->assertSame('all_time', $r['share_basis']);
        $this->assertSame('Started this year', $r['first_played_label']);
        $this->assertCount(12, $r['distribution_series']);
        $this->assertTrue($r['distribution_series'][11]['is_peak']);
        $this->assertSame(97.1, $r['distribution_series'][11]['percent']);
        $this->assertSame('hades', $r['top_games'][0]['slug']);
        $this->assertSame('https://cdn/h.png', $r['hero_url']);
    }

    public function test_recap_includes_poster_stats(): void
    {
        $r = $this->stats->compileRecap($this->user, 'year');

        $this->assertSame($this->user->name, $r['user_name']);
        $this->assertSame(2, $r['games_played']);
        $this->assertSame(2, $r['new_games']);
        $this->assertLessThanOrEqual(5, count($r['top_games']));
        $this->assertSame('/art/hades/hero', $r['hero_art_url']);
        $this->assertSame('/art/hades/cover', $r['top_games'][0]['cover_art_url']);
        // Celeste has no cover, so the collage holds only Hades.
        $this->assertSame([$this->hades->id], array_column($r['collage'], 'game_id'));

        $game = $this->stats->compileRecap($this->user, 'all', $this->hades->id);
        $this->assertSame(1, $game['games_played']);
        $this->assertSame([], $game['collage']);
    }

    public function test_week_recap_for_one_game(): void
    {
        $r = $this->stats->compileRecap($this->user, 'week', $this->hades->id);

        $this->assertSame('Week of Dec 14, 2026', $r['period_label']);
        $this->assertSame(10800, $r['total_seconds']);
        $this->assertSame(2, $r['sessions_played']);
        $this->assertSame('3h 0m', $r['playtime_label']);
        $this->assertSame(['0h', '30m', '1h', '1h 30m', '2h'], array_column($r['playtime_axis'], 'label')); // best day is 2h
        $this->assertSame(85.7, $r['share_of_total_percent']); // 10800 of 12600 this week
        $this->assertSame('First played in December 2026', $r['first_played_label']);
        $this->assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], array_column($r['distribution_series'], 'label'));
        $this->assertSame([33.3, 0.0, 66.7, 0.0, 0.0, 0.0, 0.0], array_column($r['distribution_series'], 'percent'));
        $this->assertSame([], $r['top_games']);
    }

    public function test_playtime_axis_covers_any_playtime_with_round_steps(): void
    {
        foreach ([0, 59, 1200, 1201, 7200, 90000, 720000, 720001, 5000000] as $seconds) {
            $axis = StatsCompilerService::playtimeAxis($seconds);

            $this->assertCount(5, $axis);
            $this->assertSame(0, $axis[0]['seconds']);
            $this->assertGreaterThanOrEqual(max(1, $seconds), $axis[4]['seconds']);
        }

        $this->assertSame(['0h', '5m', '10m', '15m', '20m'], array_column(StatsCompilerService::playtimeAxis(1200), 'label'));
        $this->assertSame(['0h', '100h', '200h', '300h', '400h'], array_column(StatsCompilerService::playtimeAxis(720001), 'label'));
    }

    public function test_month_and_all_time_recaps(): void
    {
        $month = $this->stats->compileRecap($this->user, 'month');
        $this->assertCount(31, $month['distribution_series']);
        $this->assertSame(97.1, $month['share_of_total_percent']); // December share of 2026
        $this->assertSame('year', $month['share_basis']);

        $all = $this->stats->compileRecap($this->user, 'all', $this->celeste->id);
        $this->assertSame('First played in June 2026', $all['first_played_label']);
        $this->assertSame(11.8, $all['share_of_total_percent']);
    }

    public function test_report_with_filters(): void
    {
        $report = $this->stats->compileReport($this->user, '2026-12-14', '2026-12-16');

        $this->assertSame(12600, $report['summary']['total_seconds']);
        $this->assertSame(3, $report['summary']['sessions']);
        $this->assertSame(3, $report['summary']['days_played']);
        $this->assertSame(2, $report['summary']['games_played']);
        $this->assertCount(3, $report['daily']);
        $this->assertCount(3, $report['sessions']);
        $this->assertSame('2026-12-16', $report['sessions'][0]['date']);

        $hadesOnly = $this->stats->compileReport($this->user, gameId: $this->hades->id, withSessions: false);
        $this->assertSame(18000, $hadesOnly['summary']['total_seconds']);
        $this->assertArrayNotHasKey('sessions', $hadesOnly);
        $this->assertSame('hades', $hadesOnly['filters']['game']['slug']);
    }

    public function test_empty_user_gets_zeroes_not_errors(): void
    {
        $empty = User::factory()->create();

        $this->assertSame(0, $this->stats->kpis($empty)['total_seconds']);
        $this->assertNull($this->stats->kpis($empty)['last_session']);
        $this->assertSame(0, $this->stats->compileRecap($empty, 'all')['longest_day_streak']);
        $this->assertNull($this->stats->compileRecap($empty, 'year')['first_played_label']);
        $this->assertSame([], $this->stats->compileReport($empty)['daily']);
    }

    public function test_format_duration(): void
    {
        $this->assertSame('0m', StatsCompilerService::formatDuration(0));
        $this->assertSame('<1m', StatsCompilerService::formatDuration(30));
        $this->assertSame('1h 30m', StatsCompilerService::formatDuration(5400));
    }
}
