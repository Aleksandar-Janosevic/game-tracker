<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ViewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_pages_render_with_required_fields(): void
    {
        $this->get('/login')->assertOk()->assertSee('name="email"', false)->assertSee('name="password"', false);
        $this->get('/register')->assertOk()
            ->assertSee('name="invite_code"', false)
            ->assertSee('name="timezone"', false)
            ->assertSee('name="password_confirmation"', false);
    }

    public function test_dashboard_renders_empty_and_populated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/')->assertOk()->assertSee('Your library is empty')->assertSee('Tracker setup');

        $game = Game::factory()->create(['title' => 'Very Long Title '.str_repeat('x', 120), 'cover_url' => null, 'hero_url' => null]);
        GameSession::factory()->for($user)->for($game)->create();

        $this->actingAs($user)->get('/')->assertOk()
            ->assertSee('Game library')
            ->assertSee('Export recap card')
            ->assertSee('line-clamp-1', false)
            ->assertSee(route('games.show', $game->slug), false);
    }

    public function test_landing_page_is_the_library_without_playtime_numbers_or_report_tools(): void
    {
        $user = User::factory()->create();
        GameSession::factory()->for($user)->create();

        $response = $this->actingAs($user)->get('/')->assertOk();

        foreach (['Total time played', 'This week', 'Last session', 'Last opened', 'Total sessions', 'Compile playing data', 'Export CSV', 'Export JSON', 'aria-label="Playtime over time"'] as $gone) {
            $response->assertDontSee($gone, false);
        }

        // The recap card lets you pick all games or one game.
        $response->assertSee('All games')->assertSee('game_id', false);
    }

    public function test_game_page_shows_the_playtime_numbers(): void
    {
        $user = User::factory()->create();
        $session = GameSession::factory()->for($user)->create();

        $response = $this->actingAs($user)->get('/games/'.$session->game->slug)->assertOk();

        foreach (['Total time played', 'This week', 'Last session', 'Last opened', 'Total sessions', 'aria-label="Playtime trend"'] as $shown) {
            $response->assertSee($shown, false);
        }
    }

    public function test_game_page_renders_with_sessions_table_and_recap(): void
    {
        $user = User::factory()->create();
        $session = GameSession::factory()->for($user)->create();

        $this->actingAs($user)->get('/games/'.$session->game->slug)->assertOk()
            ->assertSee($session->game->title)
            ->assertSee('Export recap card')
            ->assertSee(str_replace('/', '\/', route('games.recap', $session->game->slug)), false);
    }

    public function test_setup_modal_lists_tokens_and_shows_new_plain_text_token_once(): void
    {
        $user = User::factory()->create();
        config(['services.tracker.download_url' => 'https://example.com/game-tracker.exe']);

        $response = $this->actingAs($user)->followingRedirects()->from('/')->post('/tokens', ['name' => 'Gaming PC']);
        $response->assertOk()->assertSee('Gaming PC')->assertSee('Your new token')->assertSee('https://example.com/game-tracker.exe');

        $this->actingAs($user)->get('/')->assertDontSee('Your new token')->assertSee('Revoke');
    }

    public function test_art_proxy_serves_only_stored_steamgriddb_images_of_played_games(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create(['cover_url' => 'https://cdn2.steamgriddb.com/grid/a.png', 'hero_url' => 'https://evil.example.com/h.png']);
        $unplayed = Game::factory()->create(['cover_url' => 'https://cdn2.steamgriddb.com/grid/b.png']);
        GameSession::factory()->for($user)->for($game)->create();

        Http::fake(['cdn2.steamgriddb.com/*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png'])]);

        $this->get("/art/{$game->slug}/cover")->assertRedirect('/login');
        $this->actingAs($user)->get("/art/{$game->slug}/cover")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($user)->get("/art/{$game->slug}/hero")->assertNotFound();
        $this->actingAs($user)->get("/art/{$unplayed->slug}/cover")->assertNotFound();
        $this->actingAs($user)->get("/art/{$game->slug}/other")->assertNotFound();
    }

    public function test_recap_modal_renders_the_poster_markup(): void
    {
        $user = User::factory()->create();
        GameSession::factory()->for($user)->create();

        $this->actingAs($user)->get('/')->assertOk()->assertSee('Most played games')->assertSee('Games Played', false);
    }

    public function test_dashboard_has_no_top_games_chart(): void
    {
        $user = User::factory()->create();
        GameSession::factory()->for($user)->create();

        $this->actingAs($user)->get('/')->assertOk()->assertDontSee('top-games-chart', false);
    }

    public function test_time_of_day_is_gone_and_game_header_shows_recap_stats(): void
    {
        $user = User::factory()->create();
        $session = GameSession::factory()->for($user)->create();

        $this->actingAs($user)->get('/')->assertOk()->assertDontSee('Time of day')->assertDontSee('hourly', false);

        $this->actingAs($user)->get('/games/'.$session->game->slug)->assertOk()
            ->assertSee('of Total Playtime')
            ->assertSee('Sessions Played')
            ->assertSee('Day Streak')
            ->assertSee('You first played this game in')
            ->assertViewHas('recap');
    }
}
