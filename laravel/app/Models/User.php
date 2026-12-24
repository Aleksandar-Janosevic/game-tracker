<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'timezone'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = [
        'timezone' => 'UTC',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected static function booted(): void
    {
        // game_sessions rows are removed by their foreign key.
        static::deleting(function (User $user) {
            $user->tokens()->delete();
            $user->signOutOfWebsite();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        });
    }

    /**
     * The accounts listed in ADMIN_EMAIL can open the admin panel.
     */
    public function isAdmin(): bool
    {
        return self::isAdminEmail((string) $this->email);
    }

    public static function isAdminEmail(string $email): bool
    {
        $admins = array_filter(array_map(trim(...), explode(',', Str::lower((string) config('services.admin.email')))));

        return in_array($email, $admins, true);
    }

    /**
     * Give the user a generated password and return it. Tracker tokens keep working.
     */
    public function resetPassword(): string
    {
        $password = Str::password(16, symbols: false);
        $this->changePassword($password);

        return $password;
    }

    /**
     * Set a new password and sign the user out of the website everywhere else.
     */
    public function changePassword(string $password): void
    {
        DB::transaction(function () use ($password) {
            // A new remember token invalidates "remember me" cookies.
            $this->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $this->signOutOfWebsite();
        });
    }

    /**
     * Drop the user's website sessions, except the one making this request (the user's own, when they change their password).
     */
    private function signOutOfWebsite(): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $this->id)
                ->where('id', '!=', session()->getId())
                ->delete();
        }
    }

    /**
     * @return HasMany<GameSession, $this>
     */
    public function gameSessions(): HasMany
    {
        return $this->hasMany(GameSession::class);
    }

    /**
     * The user's timezone, falling back to UTC if the stored value is not a valid identifier.
     */
    public function preferredTimezone(): string
    {
        $tz = $this->timezone ?: 'UTC';

        return in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }
}
