<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConnectTest extends TestCase
{
    use RefreshDatabase;

    // The example pair from RFC 7636, appendix B.
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private const STATE = 'state-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function params(array $overrides = []): array
    {
        return array_merge([
            'port' => 50123,
            'state' => self::STATE,
            'code_challenge' => self::CHALLENGE,
            'name' => 'GAMING-PC',
        ], $overrides);
    }

    private function approve(User $user): string
    {
        $location = $this->actingAs($user)->post('/connect', $this->params())->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('http://127.0.0.1:50123/callback?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(self::STATE, $query['state']);
        $this->app['auth']->forgetGuards();

        return $query['code'];
    }

    public function test_approving_gives_the_tracker_a_working_token(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/connect?'.http_build_query($this->params()))
            ->assertOk()->assertSee('GAMING-PC')->assertSee($user->email);
        $this->assertSame(0, $user->tokens()->count());

        $code = $this->approve($user);
        $this->assertSame(0, $user->tokens()->count(), 'no token exists until the tracker asks for it');

        $token = $this->postJson('/api/connect/token', ['code' => $code, 'code_verifier' => self::VERIFIER])
            ->assertCreated()->assertJsonPath('email', $user->email)->json('token');

        $this->withToken($token)->getJson('/api/user')->assertOk()->assertJsonPath('email', $user->email);
        $stored = $user->tokens()->sole();
        $this->assertSame('GAMING-PC', $stored->name);
        $this->assertSame(['sessions:write'], $stored->abilities);
        $this->actingAs($user)->get('/connect/done')->assertOk();
    }

    public function test_a_code_works_once(): void
    {
        $code = $this->approve(User::factory()->create());
        $body = ['code' => $code, 'code_verifier' => self::VERIFIER];

        $this->postJson('/api/connect/token', $body)->assertCreated();
        $this->postJson('/api/connect/token', $body)->assertBadRequest();
    }

    public function test_a_code_is_useless_without_the_trackers_verifier(): void
    {
        $user = User::factory()->create();
        $code = $this->approve($user);

        $this->postJson('/api/connect/token', ['code' => $code, 'code_verifier' => str_repeat('x', 43)])->assertBadRequest();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_code_expires(): void
    {
        $code = $this->approve(User::factory()->create());

        $this->travel(3)->minutes();
        $this->postJson('/api/connect/token', ['code' => $code, 'code_verifier' => self::VERIFIER])->assertBadRequest();
    }

    public function test_guests_continue_to_connect_after_logging_in_or_registering(): void
    {
        config(['services.tracker.invite_code' => 'letmein']);
        $user = User::factory()->create(['password' => 'secret-pass-1']);
        $url = url('/connect').'?'.http_build_query($this->params());
        $landsOnConnect = fn ($response) => $this->assertStringContainsString('/connect?', $response->assertRedirect()->headers->get('Location'));

        $this->get($url)->assertRedirect('/login');
        $landsOnConnect($this->post('/login', ['email' => $user->email, 'password' => 'secret-pass-1']));
        $this->post('/logout');

        $this->get($url)->assertRedirect('/login');
        $landsOnConnect($this->post('/register', [
            'name' => 'New', 'email' => 'new@example.com', 'invite_code' => 'letmein',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ]));
    }

    public function test_malformed_requests_are_refused(): void
    {
        $user = User::factory()->create();

        foreach ([['port' => 80], ['port' => '50123@evil.test'], ['state' => 'short'], ['code_challenge' => 'nope']] as $bad) {
            $this->actingAs($user)->get('/connect?'.http_build_query($this->params($bad)))->assertBadRequest();
            $this->actingAs($user)->post('/connect', $this->params($bad))->assertBadRequest();
        }
    }
}
