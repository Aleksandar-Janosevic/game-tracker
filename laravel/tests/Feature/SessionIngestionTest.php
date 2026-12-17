<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SessionIngestionTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'session_uuid' => (string) Str::uuid(),
            'executable' => 'C:\\Games\\Hades\\Hades.EXE',
            'title' => 'Hades',
            'started_at' => '2026-12-10T18:00:00Z',
            'ended_at' => '2026-12-10T19:30:00Z',
            'duration_seconds' => 5400,
        ], $overrides);
    }

    private function fakeSteamGrid(): void
    {
        config(['services.steamgriddb.key' => 'test-key']);

        Http::fake([
            'www.steamgriddb.com/api/v2/search/autocomplete/*' => Http::response(['success' => true, 'data' => [['id' => 1234, 'name' => 'Hades']]]),
            'www.steamgriddb.com/api/v2/grids/game/1234*' => Http::response(['success' => true, 'data' => [['url' => 'https://cdn2.steamgriddb.com/grid/cover.png']]]),
            'www.steamgriddb.com/api/v2/heroes/game/1234*' => Http::response(['success' => true, 'data' => [['url' => 'https://cdn2.steamgriddb.com/hero/hero.png']]]),
        ]);
    }

    public function test_it_requires_a_token(): void
    {
        $this->postJson('/api/sessions', $this->payload())->assertUnauthorized();
    }

    public function test_token_needs_the_sessions_write_ability(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['read-only']);

        $this->postJson('/api/sessions', $this->payload())->assertForbidden();
    }

    public function test_it_creates_game_with_artwork_and_session(): void
    {
        $this->fakeSteamGrid();
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['sessions:write']);

        $response = $this->postJson('/api/sessions', $this->payload())
            ->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('data.game.slug', 'hades')
            ->assertJsonPath('data.game.cover_url', 'https://cdn2.steamgriddb.com/grid/cover.png')
            ->assertJsonPath('data.game.hero_url', 'https://cdn2.steamgriddb.com/hero/hero.png');

        $game = Game::firstWhere('slug', 'hades');
        $this->assertSame('hades.exe', $game->executable_name);
        $this->assertSame(1234, $game->steamgrid_id);
        $this->assertSame(5400, GameSession::first()->duration_seconds);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'grids/game/1234') && str_contains($r->url(), 'dimensions=600x900')
            && $r->hasHeader('Authorization', 'Bearer test-key'));
        Http::assertSentCount(3);
    }

    public function test_replaying_the_same_uuid_is_idempotent(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);
        $payload = $this->payload();

        $this->postJson('/api/sessions', $payload)->assertCreated();
        $this->postJson('/api/sessions', $payload)->assertOk()->assertJsonPath('created', false);

        $this->assertSame(1, GameSession::count());
    }

    public function test_uuid_owned_by_another_user_conflicts(): void
    {
        $payload = $this->payload();
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);
        $this->postJson('/api/sessions', $payload)->assertCreated();

        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);
        $this->postJson('/api/sessions', $payload)->assertStatus(409)->assertJsonMissingPath('data');
    }

    public function test_artwork_failures_never_block_ingestion(): void
    {
        config(['services.steamgriddb.key' => 'test-key']);
        Http::fake([
            '*/search/autocomplete/*' => Http::response(['success' => true, 'data' => [['id' => 99]]]),
            '*/grids/game/99*' => Http::failedConnection(),
            '*/heroes/game/99*' => Http::response(['success' => true, 'data' => []]),
        ]);
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);

        $this->postJson('/api/sessions', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.game.cover_url', null)
            ->assertJsonPath('data.game.hero_url', null);

        $this->assertSame(99, Game::first()->steamgrid_id);
    }

    public function test_no_api_key_means_no_http_calls(): void
    {
        config(['services.steamgriddb.key' => null]);
        Http::fake();
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);

        $this->postJson('/api/sessions', $this->payload())->assertCreated();

        Http::assertNothingSent();
    }

    public function test_existing_games_are_reused_by_slug_or_distinctive_executable(): void
    {
        Http::fake();
        $game = Game::factory()->create(['slug' => 'hades', 'title' => 'Hades', 'executable_name' => 'hades.exe']);
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);

        $this->postJson('/api/sessions', $this->payload())->assertCreated();
        $this->postJson('/api/sessions', $this->payload(['title' => 'HADES (Steam-less)']))->assertCreated();

        $this->assertSame(1, Game::count());
        $this->assertSame(2, $game->sessions()->count());
    }

    public function test_generic_executables_do_not_merge_different_games(): void
    {
        Game::factory()->create(['slug' => 'celeste', 'title' => 'Celeste', 'executable_name' => 'game.exe']);
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);

        $this->postJson('/api/sessions', $this->payload(['title' => 'Other Game', 'executable' => 'Game.exe']))
            ->assertCreated()
            ->assertJsonPath('data.game.slug', 'other-game');
    }

    public function test_validation_and_duration_clamp(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);

        $this->postJson('/api/sessions', $this->payload(['session_uuid' => 'nope', 'ended_at' => '2026-12-10T17:00:00Z']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['session_uuid', 'ended_at']);

        $this->postJson('/api/sessions', $this->payload(['duration_seconds' => 99999]))->assertCreated();
        $this->assertSame(5400, GameSession::first()->duration_seconds);
    }

    public function test_existing_game_without_artwork_is_retried_once_per_interval(): void
    {
        $this->fakeSteamGrid();
        $game = Game::factory()->create(['title' => 'Hades', 'slug' => 'hades', 'executable_name' => 'hades.exe', 'cover_url' => null, 'hero_url' => null, 'steamgrid_id' => null]);
        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);

        $this->postJson('/api/sessions', $this->payload())->assertCreated();

        $game->refresh();
        $this->assertSame('https://cdn2.steamgriddb.com/grid/cover.png', $game->cover_url);
        $this->assertSame('https://cdn2.steamgriddb.com/hero/hero.png', $game->hero_url);
    }

    public function test_search_falls_back_to_the_executable_name_and_prefers_exact_matches(): void
    {
        config(['services.steamgriddb.key' => 'test-key']);
        Http::fake([
            'www.steamgriddb.com/api/v2/search/autocomplete/*odd*' => Http::response(['success' => true, 'data' => []]),
            'www.steamgriddb.com/api/v2/search/autocomplete/EldenRing' => Http::response(['success' => true, 'data' => [['id' => 1, 'name' => 'Elden Ring Nightreign'], ['id' => 2, 'name' => 'EldenRing']]]),
            'www.steamgriddb.com/api/v2/grids/game/2*' => Http::response(['success' => true, 'data' => []]),
            'www.steamgriddb.com/api/v2/heroes/game/2*' => Http::response(['success' => true, 'data' => [['url' => 'https://cdn2.steamgriddb.com/hero/e.png']]]),
        ]);

        $game = Game::factory()->create(['title' => 'My odd title', 'slug' => 'odd', 'executable_name' => 'EldenRing.exe', 'cover_url' => null, 'hero_url' => null, 'steamgrid_id' => null]);
        app(\App\Services\SteamGridDbService::class)->enrich($game);

        $this->assertSame(2, $game->fresh()->steamgrid_id);
        $this->assertSame('https://cdn2.steamgriddb.com/hero/e.png', $game->fresh()->hero_url);
        $this->assertSame('Hades II', \App\Services\SteamGridDbService::termFromExecutable('C:\\Games\\Hades_II.exe'));
    }
}
