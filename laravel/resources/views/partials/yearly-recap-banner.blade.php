{{--
    Yearly recap popup: every game played this year, the date it was first played, and (on hover)
    its share of the year's playtime. Pops up by itself from December 20 to 31 until closed; after that a small green "Yearly Recap"
    button (bottom right) reopens it. Neither is rendered from January 1, because the controller only
    sends recap data from December 20 to 31.
--}}
@php
    $fmtPercent = fn ($v) => rtrim(rtrim(number_format($v, 1), '0'), '.');
@endphp
<x-modal id="yearly-recap" box-class="max-w-5xl" without-trap-focus>
    <div x-data="{ key: 'yearly-recap-closed-{{ $recap['year'] }}' }"
         x-init="
            const dialog = $root.closest('dialog');
            dialog.addEventListener('close', () => { localStorage.setItem(key, '1'); window.dispatchEvent(new CustomEvent('yearly-recap-closed')); });
            if (@js($recap['preview']) || ! localStorage.getItem(key)) $nextTick(() => dialog.showModal());
         "
         class="space-y-6">

        <div class="space-y-1 text-center">
            <p class="text-xs font-semibold uppercase tracking-widest text-primary">Your year in games</p>
            <h2 class="text-4xl font-bold tracking-tight">{{ $recap['year'] }} recap</h2>
            <p class="text-base-content/60"><span class="[@media(hover:none)]:hidden">Hover a game to see how much of your year it took. Click it for its stats.</span><span class="hidden [@media(hover:none)]:inline">The percentage is how much of your year each game took. Tap a game for its stats.</span></p>
        </div>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <x-stat title="Games played" :value="number_format($recap['games_played'])" icon="o-puzzle-piece" color="text-primary max-sm:hidden" class="border border-base-300 bg-base-200" />
            <x-stat title="Hours played" :value="number_format($recap['total_hours'], 1)" icon="o-clock" color="text-primary max-sm:hidden" class="border border-base-300 bg-base-200" />
            <x-stat title="Day streak" :value="number_format($recap['longest_day_streak'])" icon="o-fire" color="text-primary max-sm:hidden" class="border border-base-300 bg-base-200" />
            <x-stat title="New games" :value="number_format($recap['new_games'])" icon="o-sparkles" color="text-primary max-sm:hidden" class="border border-base-300 bg-base-200" />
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
                        {{-- Touch screens can't hover, so the share is always visible there --}}
                        <span class="absolute bottom-2 left-2 hidden rounded bg-primary px-1.5 py-0.5 text-xs font-semibold tabular-nums text-primary-content [@media(hover:none)]:block">{{ $fmtPercent($g['share_percent']) }}%</span>
                        <div class="absolute inset-0 flex flex-col items-center justify-center gap-1 bg-base-100/85 opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100">
                            <span class="text-3xl font-bold tabular-nums text-primary">{{ $fmtPercent($g['share_percent']) }}%</span>
                            <span class="text-xs text-base-content/70">of your {{ $recap['year'] }}</span>
                        </div>
                    </div>
                    <p class="mt-2 break-words font-medium leading-snug group-hover:text-primary">{{ $g['title'] }}</p>
                    <p class="truncate text-xs text-base-content/60">First played {{ $g['first_played_label'] }}</p>
                </a>
            @endforeach
        </div>
    </div>
</x-modal>

{{-- Reopen button: a small shiny green square in the theme's colours. --}}
<div x-data="{ show: !!localStorage.getItem('yearly-recap-closed-{{ $recap['year'] }}') }"
     x-on:yearly-recap-closed.window="show = true"
     x-show="show" x-cloak x-transition
     class="fixed bottom-5 right-5 z-40">
    <button type="button" onclick="document.getElementById('yearly-recap').showModal()"
            aria-label="Open your {{ $recap['year'] }} yearly recap" title="Your {{ $recap['year'] }} recap"
            class="yearly-recap-button group relative flex size-20 flex-col items-center justify-center gap-1 overflow-hidden rounded-box border border-emerald-300/60 bg-gradient-to-br from-emerald-400 via-emerald-500 to-emerald-700 text-primary-content shadow-lg shadow-emerald-500/30 transition hover:-translate-y-0.5 hover:shadow-emerald-400/50">
        {{-- Gloss on the top half and a light sweep across the face --}}
        <span class="pointer-events-none absolute inset-x-0 top-0 h-1/2 bg-gradient-to-b from-white/35 to-white/0" aria-hidden="true"></span>
        <span class="yr-shine pointer-events-none absolute -inset-y-4 -left-10 w-8 rotate-12 bg-white/40 blur-sm" aria-hidden="true"></span>

        <x-icon name="o-sparkles" class="relative size-7" />
        <span class="relative text-center text-[11px] font-bold leading-tight">Yearly<br>Recap</span>
    </button>
</div>

@once
    @push('head')
        <style>
            @keyframes yr-shine { 0%, 70% { transform: translateX(0) rotate(12deg) } 100% { transform: translateX(9rem) rotate(12deg) } }
            .yearly-recap-button .yr-shine { animation: yr-shine 3.5s ease-in-out infinite; }
            .yearly-recap-button:hover .yr-shine { animation-duration: 1.2s; }
            @media (prefers-reduced-motion: reduce) { .yearly-recap-button .yr-shine { animation: none; display: none; } }
        </style>
    @endpush
@endonce
