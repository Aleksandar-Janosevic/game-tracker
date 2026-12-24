<?php

namespace Tests\Feature;

use App\Models\GameSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.email' => 'boss@example.com']);
        $this->user = User::factory()->create(['name' => 'Sam', 'email' => 'sam@example.com', 'timezone' => 'UTC']);
    }

    private function details(array $changes = []): array
    {
        return $changes + ['name' => 'Sam', 'email' => 'sam@example.com', 'timezone' => 'UTC'];
    }

    public function test_guests_cannot_reach_the_account_page(): void
    {
        $this->get('/account')->assertRedirect('/login');
        $this->put('/account', $this->details())->assertRedirect('/login');
        $this->put('/account/password')->assertRedirect('/login');
        $this->delete('/account')->assertRedirect('/login');
    }

    public function test_name_and_timezone_change_without_a_password(): void
    {
        $this->actingAs($this->user)->get('/account')->assertOk()->assertSee('value="Europe/Belgrade"', false);

        $this->put('/account', $this->details(['name' => 'Samuel', 'timezone' => 'Europe/Belgrade']))->assertSessionHasNoErrors();
        $this->assertSame(['Samuel', 'Europe/Belgrade'], [$this->user->fresh()->name, $this->user->fresh()->timezone]);

        $this->put('/account', $this->details(['timezone' => 'Mars/Base']))->assertSessionHasErrors('timezone');
    }

    public function test_changing_the_email_takes_the_password(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $this->actingAs($this->user);

        $this->put('/account', $this->details(['email' => 'new@example.com']))->assertSessionHasErrors('email_password');
        $this->put('/account', $this->details(['email' => 'new@example.com', 'email_password' => 'wrong']))->assertSessionHasErrors('email_password');
        $this->assertNull(session()->getOldInput('email_password'));
        $this->put('/account', $this->details(['email' => 'Taken@example.com', 'email_password' => 'password']))->assertSessionHasErrors('email');
        $this->assertSame('sam@example.com', $this->user->fresh()->email);

        $this->put('/account', $this->details(['email' => ' New@Example.com ', 'email_password' => 'password']))->assertSessionHasNoErrors();
        $this->assertSame('new@example.com', $this->user->fresh()->email);
    }

    public function test_nobody_can_take_or_give_up_an_admin_email(): void
    {
        $this->actingAs($this->user)
            ->put('/account', $this->details(['email' => 'boss@example.com', 'email_password' => 'password']))
            ->assertSessionHasErrors('email');

        $admin = User::factory()->create(['name' => 'Boss', 'email' => 'boss@example.com']);
        $this->actingAs($admin)
            ->put('/account', $this->details(['email' => 'other@example.com', 'email_password' => 'password']))
            ->assertSessionHasErrors('email');
        $this->put('/account', $this->details(['name' => 'Big Boss', 'email' => 'boss@example.com']))->assertSessionHasNoErrors();
        $this->delete('/account', ['delete_password' => 'password'])->assertForbidden();
        $this->assertSame('Big Boss', $admin->fresh()->name);
    }

    public function test_changing_the_password_logs_out_other_browsers_only(): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert(['id' => 'other-browser', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        $this->user->createToken('PC');
        $this->actingAs($this->user);
        $new = ['password' => 'a-new-password', 'password_confirmation' => 'a-new-password'];

        $this->put('/account/password', ['current_password' => 'wrong'] + $new)->assertSessionHasErrors('current_password');
        $this->assertDatabaseHas('sessions', ['id' => 'other-browser']);

        $this->put('/account/password', ['current_password' => 'password'] + $new)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
        $this->assertTrue(Hash::check('a-new-password', $this->user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'other-browser']);
        $this->assertSame(1, $this->user->tokens()->count());
    }

    public function test_deleting_the_account_takes_the_password_and_removes_its_data(): void
    {
        GameSession::factory()->for($this->user)->create();
        $kept = GameSession::factory()->create();
        $this->user->createToken('PC');
        $this->actingAs($this->user);

        $this->delete('/account', ['delete_password' => 'wrong'])->assertSessionHasErrors('delete_password');
        $this->assertModelExists($this->user);

        $this->delete('/account', ['delete_password' => 'password'])->assertRedirect('/login');
        $this->assertGuest();
        $this->assertModelMissing($this->user);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame([$kept->id], GameSession::pluck('id')->all());
    }

    public function test_only_the_admin_sees_the_admin_panel_link(): void
    {
        $this->actingAs($this->user)->get('/')->assertSee(route('account'))->assertDontSee('Admin panel');

        $admin = User::factory()->create(['email' => 'boss@example.com']);
        $this->actingAs($admin)->get('/')->assertSee('Admin panel')->assertSee('href="'.url('/admin').'"', false);
        $this->get('/account')->assertOk()->assertDontSee('Delete account');
    }

    public function test_error_pages_use_the_app_theme(): void
    {
        Route::get('/boom', fn () => abort(500));

        $this->get('/no-such-page')->assertNotFound()->assertSee('data-theme="tracker"', false)->assertSee('Not Found');
        $this->get('/boom')->assertInternalServerError()->assertSee('data-theme="tracker"', false);
        $this->actingAs($this->user)->get('/connect')->assertBadRequest()
            ->assertSee('data-theme="tracker"', false)->assertSee('Open Game Tracker on your PC');
    }
}
