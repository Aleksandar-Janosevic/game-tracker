<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrackerLibraryApiTest extends TestCase
{
    use RefreshDatabase;

    private function fakeSteamGrid(): void
    {
        config(['services.steamgriddb.key' => 'test-key']);
        Http::fake([
            '*/search/autocomplete/*' => Http::response(['success' => true, 'data' => [['id' => 77, 'name' => 'Hades II']]]),
            '*/grids/game/77*' => Http::response(['success' => true, 'data' => [['url' => 'https://cdn2.steamgriddb.com/grid/c.png']]]),
            '*/heroes/game/77*' => Http::response(['success' => true, 'data' => [['url' => 'https://cdn2.steamgriddb.com/hero/h.png']]]),
            '*/icons/game/77*' => Http::response(['success' => true, 'data' => [['url' => 'https://cdn2.steamgriddb.com/icon/i.png']]]),
        ]);
    }

    public function test_lookup_returns_artwork_and_only_my_totals(): void
    {
        $this->fakeSteamGrid();
        $me = User::factory()->create();
        $hades = Game::factory()->create(['title' => 'Hades', 'slug' => 'hades', 'executable_name' => 'hades.exe', 'icon_url' => 'https://cdn2.steamgriddb.com/icon/x.png', 'cover_url' => 'https://a/c', 'hero_url' => 'https://a/h']);
        GameSession::factory()->for($me)->for($hades)->at('2026-12-01 10:00:00', 3600)->create();
        GameSession::factory()->for(User::factory())->for($hades)->at('2026-12-01 10:00:00', 999)->create();
        Sanctum::actingAs($me, ['sessions:write']);

        $res = $this->postJson('/api/games/lookup', ['games' => [
            ['title' => 'Hades', 'executable' => 'C:\\Games\\Hades\\Hades.exe'],
            ['title' => 'Hades II', 'executable' => 'Hades2.exe'],
        ]])->assertOk();

        $res->assertJsonPath('data.0.game.slug', 'hades')
            ->assertJsonPath('data.0.total_seconds', 3600)
            ->assertJsonPath('data.0.sessions_count', 1)
            ->assertJsonPath('data.1.game.slug', 'hades-ii')
            ->assertJsonPath('data.1.game.icon_url', 'https://cdn2.steamgriddb.com/icon/i.png')
            ->assertJsonPath('data.1.total_seconds', 0);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'icons/game/77') && str_contains($r->url(), 'mimes=image%2Fpng'));
    }

    public function test_lookup_validates_and_needs_the_ability(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['read-only']);
        $this->postJson('/api/games/lookup', ['games' => [['title' => 'X', 'executable' => 'x.exe']]])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(), ['sessions:write']);
        $this->postJson('/api/games/lookup', ['games' => []])->assertUnprocessable();
        $this->postJson('/api/games/lookup', ['games' => array_fill(0, 26, ['title' => 'X', 'executable' => 'x.exe'])])->assertUnprocessable();
    }

    public function test_rename_moves_only_my_sessions_to_the_new_title(): void
    {
        $this->fakeSteamGrid();
        $me = User::factory()->create();
        $friend = User::factory()->create();
        $wrong = Game::factory()->create(['title' => 'Hades2', 'slug' => 'hades2', 'executable_name' => 'hades2.exe']);
        GameSession::factory()->count(2)->for($me)->for($wrong)->create();
        GameSession::factory()->for($friend)->for($wrong)->create();
        Sanctum::actingAs($me, ['sessions:write']);

        $this->postJson('/api/games/rename', ['title' => 'Hades2', 'executable' => 'Hades2.exe', 'new_title' => 'Hades II'])
            ->assertOk()
            ->assertJsonPath('moved_sessions', 2)
            ->assertJsonPath('game.slug', 'hades-ii')
            ->assertJsonPath('game.icon_url', 'https://cdn2.steamgriddb.com/icon/i.png');

        $new = Game::firstWhere('slug', 'hades-ii');
        $this->assertSame(2, $me->gameSessions()->where('game_id', $new->id)->count());
        $this->assertSame(1, $wrong->sessions()->count(), "the friend's session stays on the old game");
        $this->assertSame('Hades2', $wrong->fresh()->title, 'shared catalog row is not edited');

        // Future uploads under the new title land on the same game.
        $this->postJson('/api/sessions', [
            'session_uuid' => '0b9a6a0c-5d0e-4f43-9c4a-0f1d8d3f2a11', 'executable' => 'Hades2.exe', 'title' => 'Hades II',
            'started_at' => '2026-12-10T18:00:00Z', 'ended_at' => '2026-12-10T19:00:00Z', 'duration_seconds' => 3600,
        ])->assertCreated()->assertJsonPath('data.game.slug', 'hades-ii');
    }

    public function test_rename_into_an_existing_game_merges_and_unknown_game_moves_nothing(): void
    {
        Http::fake();
        $me = User::factory()->create();
        $a = Game::factory()->create(['title' => 'Celeste Demo', 'slug' => 'celeste-demo', 'executable_name' => 'celeste.exe']);
        $b = Game::factory()->create(['title' => 'Celeste', 'slug' => 'celeste', 'executable_name' => 'celeste-full.exe']);
        GameSession::factory()->for($me)->for($a)->create();
        GameSession::factory()->for($me)->for($b)->create();
        Sanctum::actingAs($me, ['sessions:write']);

        $this->postJson('/api/games/rename', ['title' => 'Celeste Demo', 'executable' => 'celeste.exe', 'new_title' => 'Celeste'])
            ->assertOk()->assertJsonPath('moved_sessions', 1);
        $this->assertSame(2, $b->sessions()->count());

        $this->postJson('/api/games/rename', ['title' => 'Never Played', 'executable' => 'nope.exe', 'new_title' => 'Something'])
            ->assertOk()->assertJsonPath('moved_sessions', 0);
    }

    public function test_forget_deletes_only_my_history(): void
    {
        $me = User::factory()->create();
        $game = Game::factory()->create(['title' => 'Hades', 'slug' => 'hades', 'executable_name' => 'hades.exe']);
        GameSession::factory()->count(3)->for($me)->for($game)->create();
        GameSession::factory()->for(User::factory())->for($game)->create();
        Sanctum::actingAs($me, ['sessions:write']);

        $this->postJson('/api/games/forget', ['title' => 'Hades', 'executable' => 'hades.exe'])
            ->assertOk()->assertJsonPath('deleted_sessions', 3);

        $this->assertSame(1, $game->sessions()->count());
        $this->assertNotNull($game->fresh());
    }
}
