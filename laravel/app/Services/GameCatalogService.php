<?php

namespace App\Services;

use App\Models\Game;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Maps a (title, executable) pair reported by a tracker onto the shared, global games table.
 */
class GameCatalogService
{
    /**
     * Executables too generic to identify a game on their own.
     */
    private const GENERIC_EXECUTABLES = [
        'game.exe', 'launcher.exe', 'start.exe', 'main.exe', 'app.exe', 'play.exe',
        'run.exe', 'client.exe', 'bin.exe', 'nw.exe', 'electron.exe', 'javaw.exe',
        'java.exe', 'python.exe', 'pythonw.exe', 'dosbox.exe', 'retroarch.exe',
    ];

    public function __construct(private readonly SteamGridDbService $steamGrid) {}

    /**
     * Find the game by slug, then by a distinctive executable, otherwise create it.
     * A freshly created game is enriched with SteamGridDB artwork synchronously;
     * enrichment never throws, so the caller can always continue.
     */
    public function resolve(string $title, string $executable): Game
    {
        $title = trim($title);
        $executable = Game::normalizeExecutable($executable);
        $slug = Game::slugFor($title);

        if ($game = $this->find($title, $executable)) {
            return $this->retryMissingArtwork($game);
        }

        // createOrFirst survives two trackers reporting a brand new game at the same moment.
        $game = Game::createOrFirst(['slug' => $slug], [
            'title' => $title,
            'executable_name' => $executable,
        ]);

        if ($game->wasRecentlyCreated) {
            $this->steamGrid->enrich($game);
        }

        return $game;
    }

    /**
     * Games created before the API key was set, or while SteamGridDB was down, would otherwise never get artwork.
     * Retry when a session for them arrives, at most once per interval per game (the cache is the database store).
     */
    /**
     * Find or create the catalog game for an exact title, never matching by executable.
     * Used for renames, where the executable would point back at the old game.
     */
    public function resolveByTitle(string $title, string $executable): Game
    {
        $title = trim($title);

        $game = Game::createOrFirst(['slug' => Game::slugFor($title)], [
            'title' => $title,
            'executable_name' => Game::normalizeExecutable($executable),
        ]);

        return $game->wasRecentlyCreated ? $this->steamGrid->enrich($game) : $this->retryMissingArtwork($game);
    }

    /**
     * Same matching as resolve() without creating anything: by title slug, then by a
     * distinctive executable name that exactly one catalog game uses.
     */
    public function find(string $title, string $executable): ?Game
    {
        $executable = Game::normalizeExecutable($executable);

        if ($game = Game::query()->where('slug', Game::slugFor(trim($title)))->first()) {
            return $game;
        }

        if ($executable === '' || in_array($executable, self::GENERIC_EXECUTABLES, true)) {
            return null;
        }

        $byExe = Game::query()->where('executable_name', $executable)->limit(2)->get();

        return $byExe->count() === 1 ? $byExe->first() : null;
    }

    /**
     * The catalog game a user's tracker means by (title, executable), only if that user has
     * sessions for it. Tries the title first, then any game the user played with that executable.
     */
    public function findForUser(User $user, string $title, string $executable): ?Game
    {
        $played = fn (Game $g) => $user->gameSessions()->where('game_id', $g->id)->exists();

        if (($game = $this->find($title, $executable)) && $played($game)) {
            return $game;
        }

        $executable = Game::normalizeExecutable($executable);

        if ($executable === '') {
            return null;
        }

        return Game::query()
            ->where('executable_name', $executable)
            ->whereIn('id', $user->gameSessions()->select('game_id'))
            ->orderBy('id')
            ->first();
    }

    public function retryMissingArtwork(Game $game): Game
    {
        if ($game->needsArtwork() && $this->steamGrid->enabled() && Cache::add("steamgrid:retry:{$game->id}", true, now()->addHours(6))) {
            $this->steamGrid->enrich($game);
        }

        return $game;
    }
}
