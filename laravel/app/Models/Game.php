<?php

namespace App\Models;

use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable(['slug', 'title', 'executable_name', 'steamgrid_id', 'cover_url', 'hero_url', 'icon_url'])]
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'steamgrid_id' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return HasMany<GameSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(GameSession::class);
    }

    /**
     * Canonical executable name used for matching: file name only, lower case ("Hades.EXE" -> "hades.exe").
     */
    public static function normalizeExecutable(string $executable): string
    {
        $base = basename(str_replace('\\', '/', trim($executable)));

        return Str::lower($base);
    }

    public static function slugFor(string $title): string
    {
        $slug = Str::slug($title);

        return $slug !== '' ? $slug : 'game-'.substr(sha1($title), 0, 10);
    }

    public function needsArtwork(): bool
    {
        return $this->cover_url === null || $this->hero_url === null || $this->icon_url === null;
    }
}
