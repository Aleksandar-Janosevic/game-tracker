<?php

namespace App\Console\Commands;

use App\Models\Game;
use App\Services\SteamGridDbService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('games:refresh-artwork {--game= : Only this game slug} {--force : Re-resolve even games that already have artwork}')]
#[Description('Fetch missing SteamGridDB cover and hero URLs for games in the shared catalog')]
class RefreshGameArtwork extends Command
{
    public function handle(SteamGridDbService $steamGrid): int
    {
        if (! $steamGrid->enabled()) {
            $this->error('STEAMGRIDDB_API_KEY is not set.');

            return self::FAILURE;
        }

        $query = Game::query()
            ->when($this->option('game'), fn ($q, $slug) => $q->where('slug', $slug))
            ->when(! $this->option('force'), fn ($q) => $q->where(fn ($q) => $q->whereNull('cover_url')->orWhereNull('hero_url')));

        $updated = 0;

        foreach ($query->orderBy('id')->cursor() as $game) {
            if ($this->option('force')) {
                $game->forceFill(['steamgrid_id' => null, 'cover_url' => null, 'hero_url' => null]);
            }

            $steamGrid->enrich($game);

            if ($game->wasChanged() || $this->option('force')) {
                $game->save();
                $updated++;
            }

            $this->line(sprintf('%-40s cover:%s hero:%s', $game->title, $game->cover_url ? 'yes' : 'no', $game->hero_url ? 'yes' : 'no'));
        }

        $this->info("Done. {$updated} game(s) updated.");

        return self::SUCCESS;
    }
}
