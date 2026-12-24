<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GameSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private GameSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 12:00:00');
        $this->user = User::factory()->create(['timezone' => 'Europe/Belgrade']);
        // 20:00 to 08:00 the next morning in Belgrade (UTC+1), with stray seconds and an hour of PC sleep.
        $this->session = GameSession::factory()->for($this->user)->at('2026-12-18 19:00:40', 12 * 3600)->create(['duration_seconds' => 11 * 3600]);
    }

    private function edit(string $start, string $end)
    {
        return $this->actingAs($this->user)->putJson("/sessions/{$this->session->id}", ['started_at' => $start, 'ended_at' => $end]);
    }

    public function test_guests_and_other_users_cannot_touch_a_session(): void
    {
        $url = "/sessions/{$this->session->id}";
        $times = ['started_at' => '2026-12-18T20:00', 'ended_at' => '2026-12-18T23:00'];

        $this->put($url, $times)->assertRedirect('/login');
        $this->delete($url)->assertRedirect('/login');

        $this->actingAs(User::factory()->create());
        $this->putJson($url, $times)->assertNotFound();
        $this->putJson($url, [])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->deleteJson('/sessions/'.str_repeat('9', 30))->assertNotFound();

        $this->assertSame(11 * 3600, $this->session->refresh()->duration_seconds);
    }

    public function test_an_overnight_session_is_shortened_in_the_users_timezone(): void
    {
        $this->edit('2026-12-18T20:00', '2026-12-18T23:30')->assertOk()->assertJsonPath('duration_seconds', 12600);

        $this->session->refresh();
        $this->assertSame('2026-12-18 19:00:00', $this->session->started_at->toDateTimeString());
        $this->assertSame('2026-12-18 22:30:00', $this->session->ended_at->toDateTimeString());
        $this->actingAs($this->user)->get('/games/'.$this->session->game->slug)->assertOk()
            ->assertViewHas('kpis', fn (array $kpis) => $kpis['total_seconds'] === 12600);
    }

    public function test_saving_unchanged_times_keeps_the_tracked_playtime(): void
    {
        $this->edit('2026-12-18T20:00', '2026-12-19T08:00')->assertOk();

        $this->assertSame(11 * 3600, $this->session->refresh()->duration_seconds);
        $this->assertSame('2026-12-18 19:00:40', $this->session->started_at->toDateTimeString());
    }

    public function test_an_untouched_start_in_the_repeated_hour_stays_put(): void
    {
        // Clocks went back at 03:00 on October 25: 01:30 UTC is the second 02:30 of that night.
        $this->session->update(['started_at' => '2026-10-25 01:30:00', 'ended_at' => '2026-10-25 09:30:00']);

        $this->edit('2026-10-25T02:30', '2026-10-25T04:30')->assertOk()->assertJsonPath('duration_seconds', 7200);
        $this->assertSame('2026-10-25 01:30:00', $this->session->refresh()->started_at->toDateTimeString());
    }

    public function test_impossible_times_are_rejected(): void
    {
        $this->edit('2026-12-18T20:00', '2026-12-18T20:00')->assertJsonValidationErrors(['ended_at' => 'after the start']);
        $this->edit('2026-12-18T20:00', '2026-12-18T19:00')->assertJsonValidationErrors(['ended_at' => 'after the start']);
        $this->edit('2026-12-20T12:00', '2026-12-20T13:01')->assertJsonValidationErrors(['ended_at' => 'in the future']);
        $this->edit('2026-12-10T20:00', '2026-12-18T20:00')->assertJsonValidationErrors(['ended_at' => '7 days']);
        $this->edit('', 'tomorrow')->assertJsonValidationErrors(['started_at', 'ended_at']);
        $this->actingAs($this->user)->putJson("/sessions/{$this->session->id}", ['started_at' => ['x'], 'ended_at' => ['x']])->assertUnprocessable();

        $this->assertSame(11 * 3600, $this->session->refresh()->duration_seconds);
    }

    public function test_a_tracker_retry_does_not_undo_an_edit(): void
    {
        $this->edit('2026-12-18T20:00', '2026-12-18T21:00')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($this->user->createToken('PC', ['sessions:write'])->plainTextToken)->postJson('/api/sessions', [
            'session_uuid' => $this->session->session_uuid, 'title' => $this->session->game->title, 'executable' => 'game.exe',
            'started_at' => '2026-12-18T19:00:40Z', 'ended_at' => '2026-12-19T07:00:40Z', 'duration_seconds' => 39600,
        ])->assertOk()->assertJsonPath('data.duration_seconds', 3600);
    }

    public function test_deleting_removes_one_session_and_reports_when_the_game_is_empty(): void
    {
        $game = $this->session->game;
        $second = GameSession::factory()->for($this->user)->for($game)->at('2026-12-17 10:00', 3600)->create();
        $someoneElses = GameSession::factory()->for($game)->create();

        $this->actingAs($this->user)->deleteJson("/sessions/{$this->session->id}")->assertOk()->assertJsonPath('game_has_sessions', true);
        $this->assertModelMissing($this->session);
        $this->assertModelExists($second);

        $this->deleteJson("/sessions/{$second->id}")->assertOk()->assertJsonPath('game_has_sessions', false);
        $this->get("/games/{$game->slug}")->assertNotFound();
        $this->assertModelExists($someoneElses);
        $this->assertModelExists($game);
    }

    public function test_the_table_offers_both_actions_and_an_emptied_last_page_falls_back(): void
    {
        $game = Game::factory()->create();
        GameSession::factory()->count(25)->for($this->user)->for($game)->create();

        $this->actingAs($this->user)->get("/games/{$game->slug}/panel?page=2")->assertOk()
            ->assertViewHas('sessions', fn ($sessions) => $sessions->currentPage() === 1 && $sessions->count() === 25);
        $this->get('/games/'.$this->session->game->slug)->assertOk()
            ->assertSee('data-start="2026-12-18T20:00"', false)->assertSee('data-end="2026-12-19T08:00"', false)
            ->assertSee('Edit session')->assertSee('Delete session');
    }
}
