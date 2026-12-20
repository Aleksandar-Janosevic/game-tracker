<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_requires_the_invite_code(): void
    {
        config(['services.tracker.invite_code' => 'letmein']);
        $data = ['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1', 'timezone' => 'Europe/Belgrade'];

        $this->post('/register', $data + ['invite_code' => 'wrong'])->assertSessionHasErrors('invite_code');
        $this->assertGuest();

        $this->post('/register', $data + ['invite_code' => 'letmein'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
        $this->assertSame('Europe/Belgrade', User::first()->timezone);
    }

    public function test_email_casing_is_ignored_on_register_and_login(): void
    {
        config(['services.tracker.invite_code' => 'letmein']);

        $this->post('/register', ['name' => 'A', 'email' => 'Mixed.Case@Example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1', 'invite_code' => 'letmein'])
            ->assertRedirect(route('dashboard'));
        $this->assertSame('mixed.case@example.com', User::first()->email);

        $this->post('/logout');
        $this->post('/login', ['email' => ' MIXED.case@EXAMPLE.com ', 'password' => 'secret-pass-1'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    public function test_registration_is_closed_without_an_invite_code(): void
    {
        config(['services.tracker.invite_code' => '']);

        $this->post('/register', ['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1', 'invite_code' => ''])
            ->assertSessionHasErrors('invite_code');
    }

    public function test_dashboard_and_game_pages(): void
    {
        $user = User::factory()->create();
        $session = GameSession::factory()->for($user)->create();
        $other = Game::factory()->create();

        $this->get('/')->assertRedirect('/login');
        $this->actingAs($user)->get('/')->assertOk()->assertSee($session->game->title);
        $this->actingAs($user)->get('/?range=1y')->assertOk();
        $this->actingAs($user)->get('/games/'.$session->game->slug)->assertOk()->assertViewHas('sessions');
        $this->actingAs($user)->get('/games/'.$other->slug)->assertNotFound();
        $this->actingAs($user)->getJson('/games/'.$session->game->slug.'/recap?period=all')->assertOk()->assertJsonPath('sessions_played', 1);
        $this->actingAs($user)->getJson('/recap?period=month')->assertOk()->assertJsonStructure(['distribution_series', 'top_games']);
        $this->actingAs($user)->getJson('/stats/series?range=7d')->assertOk()->assertJsonCount(7, 'points');
        $this->actingAs($user)->getJson('/recap?period=decade')->assertUnprocessable();
    }

    public function test_report_and_csv_json_exports_are_gone_and_recap_takes_a_game(): void
    {
        $user = User::factory()->create();
        $session = GameSession::factory()->for($user)->create();
        $other = Game::factory()->create();

        $this->actingAs($user)->getJson('/reports?from=2026-12-01&to=2026-12-31')->assertNotFound();
        $this->actingAs($user)->get('/reports/export?format=csv')->assertNotFound();

        $this->actingAs($user)->getJson('/recap?period=all&game_id='.$session->game_id)
            ->assertOk()->assertJsonPath('scope', 'game')->assertJsonPath('sessions_played', 1);
        $this->actingAs($user)->getJson('/recap?period=all&game_id='.$other->id)->assertNotFound();
    }

    public function test_tokens_can_be_created_listed_and_revoked(): void
    {
        $user = User::factory()->create();
        $intruder = User::factory()->create();

        $created = $this->actingAs($user)->postJson('/tokens', ['name' => 'Gaming PC'])->assertCreated();
        $plain = $created->json('token');
        $id = $created->json('data.id');
        $this->assertNotEmpty($plain);

        $this->actingAs($user)->getJson('/tokens')->assertJsonPath('data.0.name', 'Gaming PC')->assertJsonMissingPath('data.0.token');

        // The token works against the API, and only the owner can revoke it.
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/user')->assertOk()->assertJsonPath('email', $user->email);
        $this->app['auth']->forgetGuards();
        $this->actingAs($intruder)->deleteJson("/tokens/{$id}")->assertNotFound();
        $this->actingAs($user)->deleteJson("/tokens/{$id}")->assertOk();
        $this->assertSame(0, $user->tokens()->count());

        $this->actingAs($user)->from('/')->post('/tokens')->assertRedirect('/')->assertSessionHas('plain_text_token');
    }
}
