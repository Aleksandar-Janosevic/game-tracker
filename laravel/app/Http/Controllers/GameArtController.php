<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\GameSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * GET /art/{game:slug}/{type} : same-origin proxy for a game's stored SteamGridDB artwork.
 *
 * The recap card is rendered to PNG in the browser, which needs CORS-clean images. Only the URL already
 * saved on the game is ever fetched (never a caller-supplied URL) and only from SteamGridDB hosts.
 */
class GameArtController extends Controller
{
    public function show(Request $request, Game $game, string $type): Response
    {
        abort_unless(in_array($type, ['cover', 'hero'], true), 404);
        abort_unless(GameSession::query()->ownedBy($request->user())->where('game_id', $game->id)->exists(), 404);

        $url = $game->{$type.'_url'};
        abort_unless(is_string($url) && self::isAllowed($url), 404);

        try {
            $upstream = Http::connectTimeout(3)->timeout(10)->accept('image/*')->get($url);
        } catch (Throwable) {
            abort(502);
        }

        $contentType = (string) $upstream->header('Content-Type');
        abort_unless($upstream->successful() && str_starts_with($contentType, 'image/'), 502);

        return response($upstream->body(), 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, max-age=604800, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function isAllowed(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');

        return ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['port'])
            && ($host === 'steamgriddb.com' || str_ends_with($host, '.steamgriddb.com'));
    }
}
