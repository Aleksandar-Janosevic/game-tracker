{{--
    Yearly recap popup: every game played this year, the date it was first played, and (on hover)
    its share of the year's playtime. Pops up by itself from December 20 to 31 until closed; after that a festive "Yearly Recap"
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

{{-- Festive reopen button: red pill, Santa hat, little tree with twinkling lights, yellow letters. --}}
<div x-data="{ show: !!localStorage.getItem('yearly-recap-closed-{{ $recap['year'] }}') }"
     x-on:yearly-recap-closed.window="show = true"
     x-show="show" x-cloak x-transition
     class="fixed bottom-5 right-5 z-40">
    <button type="button" onclick="document.getElementById('yearly-recap').showModal()"
            aria-label="Open your {{ $recap['year'] }} yearly recap"
            class="yearly-recap-button group relative flex items-center gap-2 rounded-full border-2 border-yellow-400/70 bg-red-700 py-2 pl-3 pr-4 font-bold text-yellow-300 shadow-lg shadow-red-950/60 transition hover:-translate-y-0.5 hover:bg-red-600">
        {{-- Santa hat sitting on the top-left edge --}}
        <svg viewBox="0 0 40 32" class="pointer-events-none absolute -left-3 -top-5 size-10 -rotate-12" aria-hidden="true">
            <path d="M6 24 C10 10, 22 2, 32 6 C28 10, 27 16, 30 24 Z" fill="#dc2626" stroke="#7f1d1d" stroke-width="1"/>
            <rect x="3" y="22" width="30" height="7" rx="3.5" fill="#f8fafc"/>
            <circle cx="33" cy="6" r="4" fill="#f8fafc"/>
        </svg>

        {{-- Little tree with lights --}}
        <svg viewBox="0 0 24 28" class="size-6 shrink-0" aria-hidden="true">
            <polygon points="12,1 13.2,4 16.4,4 13.8,5.9 14.8,9 12,7.1 9.2,9 10.2,5.9 7.6,4 10.8,4" fill="#facc15"/>
            <path d="M12 6 L19 14 H15.5 L21 21 H3 L8.5 14 H5 Z" fill="#16a34a" stroke="#14532d" stroke-width="0.8"/>
            <rect x="10.5" y="21" width="3" height="4" fill="#92400e"/>
            <circle class="yr-light" cx="10" cy="12" r="1.1" fill="#facc15"/>
            <circle class="yr-light yr-d1" cx="14" cy="14.5" r="1.1" fill="#38bdf8"/>
            <circle class="yr-light yr-d2" cx="8" cy="18" r="1.1" fill="#f472b6"/>
            <circle class="yr-light" cx="13" cy="19" r="1.1" fill="#fde047"/>
            <circle class="yr-light yr-d1" cx="17" cy="19.5" r="1.1" fill="#fb923c"/>
        </svg>

        <span class="whitespace-nowrap text-sm tracking-tight">Yearly Recap</span>

        {{-- String of lights along the bottom edge --}}
        <span class="pointer-events-none absolute -bottom-1.5 left-6 right-4 flex justify-between" aria-hidden="true">
            @foreach (['#facc15', '#38bdf8', '#f472b6', '#4ade80', '#fb923c', '#facc15'] as $i => $c)
                <span class="yr-light {{ ['', 'yr-d1', 'yr-d2'][$i % 3] }} size-2 rounded-full ring-1 ring-red-950" style="background: {{ $c }}"></span>
            @endforeach
        </span>
    </button>
</div>

@once
    @push('head')
        <style>
            @keyframes yr-twinkle { 0%, 100% { opacity: 1 } 50% { opacity: .35 } }
            .yearly-recap-button .yr-light { animation: yr-twinkle 1.6s ease-in-out infinite; }
            .yearly-recap-button .yr-d1 { animation-delay: .5s; }
            .yearly-recap-button .yr-d2 { animation-delay: 1s; }
            @media (prefers-reduced-motion: reduce) { .yearly-recap-button .yr-light { animation: none; } }
        </style>
    @endpush
@endonce
