{{--
    Yearly recap popup: every game played this year, the date it was first played, and (on hover)
    its share of the year's playtime. Shown from December 20 until closed, once per year per browser.
--}}
@php
    $fmtPercent = fn ($v) => rtrim(rtrim(number_format($v, 1), '0'), '.');
@endphp
<x-modal id="yearly-recap" box-class="max-w-5xl" without-trap-focus>
    <div x-data="{ key: 'yearly-recap-closed-{{ $recap['year'] }}' }"
         x-init="
            const dialog = $root.closest('dialog');
            dialog.addEventListener('close', () => localStorage.setItem(key, '1'));
            if (@js($recap['preview']) || ! localStorage.getItem(key)) $nextTick(() => dialog.showModal());
         "
         class="space-y-6">

        <div class="space-y-1 text-center">
            <p class="text-xs font-semibold uppercase tracking-widest text-primary">Your year in games</p>
            <h2 class="text-4xl font-bold tracking-tight">{{ $recap['year'] }} recap</h2>
            <p class="text-base-content/60">Hover a game to see how much of your year it took. Click it for its stats.</p>
        </div>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <x-stat title="Games played" :value="number_format($recap['games_played'])" icon="o-puzzle-piece" color="text-primary" class="border border-base-300 bg-base-200" />
            <x-stat title="Hours played" :value="number_format($recap['total_hours'], 1)" icon="o-clock" color="text-primary" class="border border-base-300 bg-base-200" />
            <x-stat title="Day streak" :value="number_format($recap['longest_day_streak'])" icon="o-fire" color="text-primary" class="border border-base-300 bg-base-200" />
            <x-stat title="New games" :value="number_format($recap['new_games'])" icon="o-sparkles" color="text-primary" class="border border-base-300 bg-base-200" />
        </div>

        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6">
            @foreach ($recap['games'] as $g)
                <a href="{{ $g['url'] }}" class="group block min-w-0">
                    <div class="relative aspect-[2/3] overflow-hidden rounded-box border border-base-300 bg-base-200 transition-colors group-hover:border-primary">
                        @if ($g['cover_art_url'])
                            <img src="{{ $g['cover_art_url'] }}" alt="" loading="lazy" class="h-full w-full object-cover">
                        @else
                            <div class="flex h-full items-center justify-center p-3 text-center text-xs text-base-content/40">{{ $g['title'] }}</div>
                        @endif
                        <div class="absolute inset-0 flex flex-col items-center justify-center gap-1 bg-base-100/85 opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100">
                            <span class="text-3xl font-bold tabular-nums text-primary">{{ $fmtPercent($g['share_percent']) }}%</span>
                            <span class="text-xs text-base-content/70">of your {{ $recap['year'] }}</span>
                        </div>
                    </div>
                    <p class="mt-2 truncate font-medium group-hover:text-primary">{{ $g['title'] }}</p>
                    <p class="truncate text-xs text-base-content/60">First played {{ $g['first_played_label'] }}</p>
                </a>
            @endforeach
        </div>
    </div>
</x-modal>
