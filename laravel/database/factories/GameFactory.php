<?php

namespace Database\Factories;

use App\Models\Game;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Game>
 */
class GameFactory extends Factory
{
    public function definition(): array
    {
        $title = fake()->unique()->words(3, true);

        return [
            'slug' => Game::slugFor($title),
            'title' => ucwords($title),
            'executable_name' => Game::normalizeExecutable(str_replace(' ', '', $title).'.exe'),
            'steamgrid_id' => null,
            'cover_url' => null,
            'hero_url' => null,
        ];
    }
}
