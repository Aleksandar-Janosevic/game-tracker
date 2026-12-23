<?php

namespace Tests\Feature;

use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.password' => 'admin-secret']);
    }

    private function loginAsAdmin(): void
    {
        $this->post('/admin/login', ['username' => 'admin', 'password' => 'admin-secret'])->assertRedirect(route('admin.users.index'));
    }

    public function test_guests_and_regular_users_cannot_reach_the_panel(): void
    {
        $user = User::factory()->create();

        foreach ([null, $user] as $visitor) {
            if ($visitor) {
                $this->actingAs($visitor);
            }
            $this->get('/admin')->assertRedirect(route('admin.login'));
            $this->post("/admin/users/{$user->id}/reset-password")->assertRedirect(route('admin.login'));
            $this->delete("/admin/users/{$user->id}")->assertRedirect(route('admin.login'));
        }

        $this->assertModelExists($user);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_login_needs_the_admin_username_and_password(): void
    {
        $this->get('/admin/login')->assertOk();
        $this->post('/admin/login', ['username' => 'admin', 'password' => 'nope'])->assertSessionHasErrors('username');
        $this->post('/admin/login', ['username' => 'root', 'password' => 'admin-secret'])->assertSessionHasErrors('username');
        $this->get('/admin')->assertRedirect(route('admin.login'));

        $this->loginAsAdmin();
        $this->get('/admin')->assertOk();
        $this->assertGuest(); // no user account is involved

        $this->post('/admin/logout')->assertRedirect(route('admin.login'));
        $this->get('/admin')->assertRedirect(route('admin.login'));
    }

    public function test_panel_is_closed_without_a_configured_password(): void
    {
        config(['services.admin.password' => null]);

        $this->post('/admin/login', ['username' => 'admin', 'password' => ''])->assertSessionHasErrors();
        $this->post('/admin/login', ['username' => 'admin', 'password' => 'x'])->assertSessionHasErrors('username');
        $this->get('/admin')->assertRedirect(route('admin.login'));
    }

    public function test_changing_the_password_signs_the_admin_out(): void
    {
        $this->loginAsAdmin();
        config(['services.admin.password' => 'rotated']);

        $this->get('/admin')->assertRedirect(route('admin.login'));
    }

    public function test_login_attempts_are_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['username' => 'admin', 'password' => 'nope'])->assertStatus(302);
        }

        $this->post('/admin/login', ['username' => 'admin', 'password' => 'admin-secret'])->assertTooManyRequests();
    }

    public function test_user_login_is_recorded_and_listed(): void
    {
        $user = User::factory()->create(['name' => 'Mira', 'email' => 'mira@example.com']);
        User::factory()->create(['name' => 'Never Logged In']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('CF-Connecting-IP', '198.51.100.1') // ignored outside Laravel Cloud
            ->post('/login', ['email' => 'mira@example.com', 'password' => 'password']);

        $this->assertSame('203.0.113.7', $user->fresh()->last_login_ip);
        $this->assertNotNull($user->fresh()->last_login_at);

        $this->loginAsAdmin();
        $this->get('/admin')->assertOk()
            ->assertSeeInOrder(['Mira', 'mira@example.com', '203.0.113.7', 'Never Logged In']);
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

    public function test_reset_password_shows_a_working_password_once_and_signs_the_user_out(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->createToken('pc');
        foreach ([$user, $other] as $owner) {
            DB::table('sessions')->insert(['id' => 'session-'.$owner->id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }

        $this->loginAsAdmin();
        $this->post("/admin/users/{$user->id}/reset-password")->assertRedirect(route('admin.users.index'));
        $password = session('new_password')['password'];

        $this->get('/admin')->assertSee($password);
        $this->get('/admin')->assertDontSee($password);
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertNotSame($user->remember_token, $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'session-'.$user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'session-'.$other->id]);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_delete_removes_only_that_account_and_its_data(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        GameSession::factory()->for($user)->create();
        GameSession::factory()->for($other)->create();
        $user->createToken('pc');
        $other->createToken('pc');

        // Same browser is also logged in as the deleted user: the admin session must survive.
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->loginAsAdmin();
        $this->delete("/admin/users/{$user->id}")->assertRedirect(route('admin.users.index'));

        $this->get('/admin')->assertOk()->assertDontSee($user->email)->assertSee($other->email);
        $this->assertGuest();
        $this->assertModelMissing($user);
        $this->assertDatabaseMissing('game_sessions', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
        $this->assertSame(1, $other->gameSessions()->count());
        $this->assertSame(1, $other->tokens()->count());
    }
}
