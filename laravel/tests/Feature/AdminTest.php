<?php

namespace Tests\Feature;

use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/nova-api/users';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.email' => 'Boss@example.com, second@example.com']);
        $this->admin = User::factory()->create(['name' => 'Boss', 'email' => 'boss@example.com']);
    }

    private function resetPassword(User $user): TestResponse
    {
        return $this->postJson(self::API.'/action?action=reset-password', ['resources' => (string) $user->id]);
    }

    public function test_guests_are_sent_to_the_admin_login(): void
    {
        $user = User::factory()->create();

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk();
        $this->getJson(self::API)->assertUnauthorized();
        $this->deleteJson(self::API, ['resources' => [$user->id]])->assertUnauthorized();
        $this->resetPassword($user)->assertUnauthorized();
        $this->assertModelExists($user);
    }

    public function test_regular_users_are_refused(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin')->assertForbidden();
        $this->getJson(self::API)->assertForbidden();
        $this->deleteJson(self::API, ['resources' => [$this->admin->id]])->assertForbidden();
        $this->resetPassword($this->admin)->assertForbidden();
        $this->assertModelExists($this->admin);
        $this->assertTrue(Hash::check('password', $this->admin->fresh()->password));
    }

    public function test_regular_users_are_refused_in_local_too(): void
    {
        $this->app['env'] = 'local'; // Nova's default lets everyone in here

        $this->actingAs(User::factory()->create())->getJson(self::API)->assertForbidden();
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([' , '])]
    public function test_panel_is_closed_without_a_configured_admin(?string $email): void
    {
        config(['services.admin.email' => $email]);

        $this->actingAs($this->admin)->get('/admin')->assertForbidden();
    }

    public function test_admin_logs_in_with_their_account_in_any_email_casing(): void
    {
        $this->post('/admin/login', ['email' => 'boss@example.com', 'password' => 'nope'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/admin/login', ['email' => 'BOSS@example.com', 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($this->admin);
        $this->get('/admin')->assertRedirect('/admin/resources/users');
        $this->get('/admin/resources/users')->assertOk();
    }

    public function test_login_attempts_are_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/admin/login', ['email' => 'boss@example.com', 'password' => 'nope'])->assertUnprocessable();
        }

        $this->postJson('/admin/login', ['email' => 'boss@example.com', 'password' => 'password'])->assertTooManyRequests();
    }

    public function test_nova_adds_no_public_account_routes(): void
    {
        foreach (['/forgot-password', '/two-factor-challenge', '/passkeys/login/options', '/admin/password/reset', '/admin/user-security/passkeys/login/options'] as $uri) {
            $this->get($uri)->assertNotFound();
        }
    }

    public function test_list_shows_only_username_email_ip_and_last_login(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('CF-Connecting-IP', '198.51.100.1') // ignored outside Laravel Cloud
            ->post('/admin/login', ['email' => 'boss@example.com', 'password' => 'password']);
        $never = User::factory()->create();

        $response = $this->getJson(self::API)->assertOk();

        $this->assertSame([$this->admin->id, $never->id], $response->json('resources.*.id.value'));
        $this->assertSame(['Username', 'Email', 'IP', 'Last login'], $response->json('resources.0.fields.*.name'));
        $this->assertSame(['Boss', 'boss@example.com', '203.0.113.7'], array_slice($response->json('resources.0.fields.*.value'), 0, 3));
        $this->assertNotNull($response->json('resources.0.fields.3.value'));
        $this->assertNull($response->json('resources.1.fields.3.value'));
    }

    public function test_cloudflare_visitor_ip_is_used_on_laravel_cloud(): void
    {
        $user = User::factory()->create();
        $_SERVER['LARAVEL_CLOUD'] = $_ENV['LARAVEL_CLOUD'] = '1';

        try {
            $this->withHeader('CF-Connecting-IP', '2001:db8::7')->post('/login', ['email' => $user->email, 'password' => 'password']);
        } finally {
            unset($_SERVER['LARAVEL_CLOUD'], $_ENV['LARAVEL_CLOUD']);
        }

        $this->assertSame('2001:db8::7', $user->fresh()->last_login_ip);
    }

    public function test_accounts_cannot_be_created_viewed_or_edited(): void
    {
        $user = User::factory()->create(['name' => 'Mira']);
        $this->actingAs($this->admin);
        $data = ['name' => 'Changed', 'email' => 'changed@example.com', 'password' => 'secret-secret'];

        $this->postJson(self::API, $data)->assertForbidden();
        $this->putJson(self::API.'/'.$user->id, $data)->assertForbidden();
        $this->getJson(self::API.'/'.$user->id)->assertForbidden();
        $this->assertSame('Mira', $user->fresh()->name);
        $this->assertDatabaseMissing('users', ['email' => 'changed@example.com']);
    }

    public function test_reset_password_returns_a_working_password_and_signs_the_user_out(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->createToken('pc');
        foreach ([$user, $other] as $owner) {
            DB::table('sessions')->insert(['id' => 'session-'.$owner->id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }

        $response = $this->actingAs($this->admin)->resetPassword($user)->assertOk()->assertJsonPath('modal.component', 'new-password-modal');
        $password = $response->json('modal.payload.password');

        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertNotSame($user->remember_token, $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'session-'.$user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'session-'.$other->id]);
        $this->assertSame(1, $user->tokens()->count());
        // Nova logs who ran the action, never the password.
        $this->assertDatabaseCount('action_events', 1);
        $this->assertStringNotContainsString($password, json_encode(DB::table('action_events')->get()));
    }

    public function test_delete_removes_only_that_account_and_its_data(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        GameSession::factory()->for($user)->create();
        GameSession::factory()->for($other)->create();
        $user->createToken('pc');
        $other->createToken('pc');

        $this->actingAs($this->admin)->deleteJson(self::API, ['resources' => [$user->id]])->assertOk();

        $this->assertModelMissing($user);
        $this->assertDatabaseMissing('game_sessions', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
        $this->assertSame(1, $other->gameSessions()->count());
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_admin_cannot_delete_their_own_account(): void
    {
        $this->actingAs($this->admin)->deleteJson(self::API, ['resources' => [$this->admin->id]]);
        $this->deleteJson(self::API, ['resources' => 'all']);

        $this->assertModelExists($this->admin);
    }
}
