<?php

namespace App\Services;

use App\Models\Game;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolves a game on SteamGridDB and stores its artwork URLs on the shared games table.
 *
 * Every public method is failure tolerant: a missing key, a timeout, a 404 or a malformed
 * payload yields null for that asset and never throws, so session ingestion is not blocked.
 */
class SteamGridDbService
{
    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $baseUrl = 'https://www.steamgriddb.com/api/v2',
        private readonly float $connectTimeout = 3.0,
        private readonly float $timeout = 6.0,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            apiKey: config('services.steamgriddb.key'),
            baseUrl: rtrim((string) config('services.steamgriddb.base_url'), '/'),
            connectTimeout: (float) config('services.steamgriddb.connect_timeout', 3),
            timeout: (float) config('services.steamgriddb.timeout', 6),
        );
    }

    public function enabled(): bool
    {
        return filled($this->apiKey);
    }

    /**
     * Fill in steamgrid_id, cover_url and hero_url for a game where they are missing.
     * Saves only the columns that changed. Returns the same (possibly updated) model.
     */
    public function enrich(Game $game): Game
    {
        if (! $this->enabled() || ! $game->needsArtwork()) {
            return $game;
        }

        $steamGridId = $game->steamgrid_id
            ?? $this->searchGameId($game->title)
            ?? $this->searchGameId(self::termFromExecutable($game->executable_name));

        if ($steamGridId === null) {
            return $game;
        }

        $artwork = $this->fetchArtwork($steamGridId);

        $game->forceFill(array_filter([
            'steamgrid_id' => $steamGridId,
            'cover_url' => $game->cover_url ?? $artwork['cover_url'],
            'hero_url' => $game->hero_url ?? $artwork['hero_url'],
            'icon_url' => $game->icon_url ?? $artwork['icon_url'],
        ], fn ($value) => $value !== null));

        if ($game->isDirty()) {
            $game->save();
        }

        return $game;
    }

    /**
     * GET /search/autocomplete/{term} and return the best match's id.
     */
    public function searchGameId(string $term): ?int
    {
        $term = trim($term);

        if (! $this->enabled() || $term === '') {
            return null;
        }

        try {
            $response = $this->request()->get('/search/autocomplete/'.rawurlencode($term));
        } catch (Throwable $e) {
            $this->logFailure('search', $term, $e->getMessage());

            return null;
        }

        if (! $response->successful() || $response->json('success') === false) {
            $this->logFailure('search', $term, 'HTTP '.$response->status());

            return null;
        }

        $results = $response->json('data');

        if (! is_array($results) || $results === []) {
            $this->logFailure('search', $term, 'no results');

            return null;
        }

        // Prefer an exact (case-insensitive) name match over the first autocomplete suggestion.
        $needle = mb_strtolower($term);
        foreach ($results as $result) {
            if (is_array($result) && is_numeric($result['id'] ?? null) && mb_strtolower((string) ($result['name'] ?? '')) === $needle) {
                return (int) $result['id'];
            }
        }

        $id = $results[0]['id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * "eldenring.exe" / "Hades_II.exe" -> "eldenring" / "Hades II", a fallback search term when the title finds nothing.
     */
    public static function termFromExecutable(string $executable): string
    {
        $name = preg_replace('/\.(exe|x86_64|bin|app)$/i', '', basename(str_replace('\\', '/', $executable))) ?? '';

        return trim(preg_replace('/[\s_\-]+/', ' ', $name) ?? '');
    }

    /**
     * Fetch the 600x900 grid, the hero banner and the square icon at the same time with Http::pool.
     *
     * @return array{cover_url: ?string, hero_url: ?string, icon_url: ?string}
     */
    public function fetchArtwork(int $steamGridId): array
    {
        $empty = ['cover_url' => null, 'hero_url' => null, 'icon_url' => null];

        if (! $this->enabled()) {
            return $empty;
        }

        try {
            $responses = Http::pool(fn (Pool $pool) => [
                $this->configure($pool->as('cover'))
                    ->get("/grids/game/{$steamGridId}", [
                        'dimensions' => '600x900',
                        'types' => 'static',
                        'nsfw' => 'false',
                        'humor' => 'false',
                    ]),
                $this->configure($pool->as('hero'))
                    ->get("/heroes/game/{$steamGridId}", [
                        'types' => 'static',
                        'nsfw' => 'false',
                        'humor' => 'false',
                    ]),
                // PNG only: the desktop tracker decodes PNG, and .ico files are often tiny.
                $this->configure($pool->as('icon'))
                    ->get("/icons/game/{$steamGridId}", [
                        'types' => 'static',
                        'mimes' => 'image/png',
                        'nsfw' => 'false',
                        'humor' => 'false',
                    ]),
            ]);
        } catch (Throwable $e) {
            $this->logFailure('artwork', (string) $steamGridId, $e->getMessage());

            return $empty;
        }

        $cover = $this->firstUrl($responses['cover'] ?? null, 'cover', $steamGridId);

        // Not every game has a 600x900 grid; fall back to the other portrait sizes rather than showing nothing.
        if ($cover === null && ($responses['cover'] ?? null) instanceof Response && $responses['cover']->successful()) {
            try {
                $fallback = $this->request()->get("/grids/game/{$steamGridId}", [
                    'dimensions' => '342x482,660x930',
                    'types' => 'static',
                    'nsfw' => 'false',
                    'humor' => 'false',
                ]);
                $cover = $this->firstUrl($fallback, 'cover-fallback', $steamGridId);
            } catch (Throwable $e) {
                $this->logFailure('cover-fallback', (string) $steamGridId, $e->getMessage());
            }
        }

        return [
            'cover_url' => $cover,
            'hero_url' => $this->firstUrl($responses['hero'] ?? null, 'hero', $steamGridId),
            'icon_url' => $this->firstUrl($responses['icon'] ?? null, 'icon', $steamGridId),
        ];
    }

    private function request(): PendingRequest
    {
        return $this->configure(Http::createPendingRequest());
    }

    private function configure(PendingRequest $request): PendingRequest
    {
        return $request
            ->baseUrl($this->baseUrl)
            ->withToken((string) $this->apiKey)
            ->acceptJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }

    /**
     * A pooled entry is a Response, or an exception object when the request failed to connect.
     */
    private function firstUrl(mixed $response, string $asset, int $steamGridId): ?string
    {
        if ($response instanceof ConnectionException || $response instanceof Throwable) {
            $this->logFailure($asset, (string) $steamGridId, $response->getMessage());

            return null;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            $status = $response instanceof Response ? $response->status() : 'no response';
            $this->logFailure($asset, (string) $steamGridId, "HTTP {$status}");

            return null;
        }

        $url = $response->json('data.0.url');

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    private function logFailure(string $what, string $subject, string $reason): void
    {
        Log::warning("SteamGridDB {$what} lookup failed", ['subject' => $subject, 'reason' => $reason]);
    }
}
