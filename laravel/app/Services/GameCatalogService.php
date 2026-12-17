<?php

namespace App\Services;

use App\Models\Game;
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

        if ($game = Game::query()->where('slug', $slug)->first()) {
            return $this->retryMissingArtwork($game);
        }

        if (! in_array($executable, self::GENERIC_EXECUTABLES, true)) {
            $byExe = Game::query()->where('executable_name', $executable)->limit(2)->get();

            if ($byExe->count() === 1) {
                return $this->retryMissingArtwork($byExe->first());
            }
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
    private function retryMissingArtwork(Game $game): Game
    {
        if ($game->needsArtwork() && $this->steamGrid->enabled() && Cache::add("steamgrid:retry:{$game->id}", true, now()->addHours(6))) {
            $this->steamGrid->enrich($game);
        }

        return $game;
    }
}
