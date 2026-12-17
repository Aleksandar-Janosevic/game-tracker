<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $this->actingAs($user)->get('/')->assertOk()->assertSee('No playtime yet')->assertSee('Tracker Setup');

        $game = Game::factory()->create(['title' => 'Very Long Title '.str_repeat('x', 120), 'cover_url' => null, 'hero_url' => null]);
        GameSession::factory()->for($user)->for($game)->create();

        $this->actingAs($user)->get('/')->assertOk()
            ->assertSee('Export Recap Card')
            ->assertSee('Compile playing data')
            ->assertSee('line-clamp-1', false)
            ->assertSee(route('games.show', $game->slug), false);
    }

    public function test_game_page_renders_with_sessions_table_and_recap(): void
    {
        $user = User::factory()->create();
        $session = GameSession::factory()->for($user)->create();

        $this->actingAs($user)->get('/games/'.$session->game->slug)->assertOk()
            ->assertSee($session->game->title)
            ->assertSee('Export Recap Card')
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
}
