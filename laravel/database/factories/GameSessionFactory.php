<?php

namespace Database\Factories;

use App\Models\Game;
use App\Models\GameSession;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<GameSession>
 */
class GameSessionFactory extends Factory
{
    public function definition(): array
    {
        $started = now()->subDays(fake()->numberBetween(0, 60))->subMinutes(fake()->numberBetween(0, 1440))->startOfMinute();
        $duration = fake()->numberBetween(300, 4 * 3600);

        return [
            'user_id' => User::factory(),
            'game_id' => Game::factory(),
            'session_uuid' => (string) Str::uuid(),
            'started_at' => $started,
            'ended_at' => $started->copy()->addSeconds($duration),
            'duration_seconds' => $duration,
        ];
    }

    /**
     * A session starting at a fixed UTC time with a fixed length.
     */
    public function at(string $startedAtUtc, int $seconds): static
    {
        return $this->state(function () use ($startedAtUtc, $seconds) {
            $start = Carbon::parse($startedAtUtc, 'UTC');

            return [
                'started_at' => $start,
                'ended_at' => $start->copy()->addSeconds($seconds),
                'duration_seconds' => $seconds,
            ];
        });
    }
}
