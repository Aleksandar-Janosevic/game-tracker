@php
    use App\Services\StatsCompilerService as S;
    $delta = $kpis['week_delta_percent'];
@endphp
@extends('layouts.app', ['title' => $game['title']])

@section('content')
    @include('partials.chart-setup')

    <div class="space-y-8">
        <a href="{{ route('dashboard') }}" class="inline-flex items-center gap-1 text-sm text-zinc-500 hover:text-zinc-100">
            <i data-lucide="arrow-left" stroke-width="1.5" class="size-4"></i> Dashboard
        </a>

        {{-- Hero header: art as the background, title and stat strip on the right, monthly share chart below --}}
        <section class="relative overflow-hidden rounded-lg border border-zinc-800 bg-zinc-900">
            @if ($game['hero_url'])
                <img src="{{ $game['hero_url'] }}" alt="" class="absolute inset-0 h-full w-full object-cover">
            @endif
            <div class="absolute inset-0 {{ $game['hero_url'] ? 'bg-zinc-950/70' : 'bg-zinc-900' }}"></div>

            <div class="relative space-y-6 p-6">
                <div class="flex flex-wrap items-start justify-between gap-6">
                    <div class="aspect-[2/3] w-24 shrink-0 overflow-hidden rounded-md border border-zinc-700 bg-zinc-950 sm:w-28">
                        @if ($game['cover_url'])
                            <img src="{{ $game['cover_url'] }}" alt="" class="h-full w-full object-cover">
                        @else
                            <div class="flex h-full items-center justify-center text-zinc-700"><i data-lucide="image-off" stroke-width="1.5" class="size-6"></i></div>
                        @endif
                    </div>

                    <div class="min-w-0 flex-1 text-right">
                        <h1 class="truncate text-3xl font-bold tracking-tight text-zinc-50 sm:text-5xl">{{ $game['title'] }}</h1>
                        <p class="mt-1 truncate font-mono text-xs text-zinc-400">{{ $game['executable_name'] }}</p>

                        <dl class="mt-6 flex flex-wrap items-start justify-end gap-x-8 gap-y-4 tabular-nums">
                            <div class="flex flex-col text-center">
                                <dt class="order-2 text-xs text-zinc-300">of Total Playtime</dt>
                                <dd class="text-3xl font-bold text-zinc-50 sm:text-4xl">{{ rtrim(rtrim(number_format($recap['share_of_total_percent'], 1), '0'), '.') }}%</dd>
                            </div>
                            <div class="flex flex-col text-center">
                                <dt class="order-2 text-xs text-zinc-300">Sessions Played</dt>
                                <dd class="text-3xl font-bold text-zinc-50 sm:text-4xl">{{ number_format($recap['sessions_played']) }}</dd>
                            </div>
                            <div class="flex flex-col text-center">
                                <dt class="order-2 text-xs text-zinc-300">Day Streak</dt>
                                <dd class="text-3xl font-bold text-zinc-50 sm:text-4xl">{{ $recap['longest_day_streak'] }}</dd>
                            </div>
                            <div class="flex flex-col items-center gap-1 text-xs text-zinc-300">
                                <i data-lucide="timer" stroke-width="1.5" class="size-8 text-zinc-50"></i>
                                <span>{{ $recap['first_played_label'] ?? 'No sessions yet' }}</span>
                            </div>
                        </dl>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4">
                    <p class="text-sm text-zinc-200">
                        {{ $recap['first_played_at'] ? 'You first played this game in '.$recap['first_played_at']->format('F Y').'.' : '' }}
                        <span class="text-zinc-400">Share of playtime by month, {{ $recap['period_label'] }}.</span>
                    </p>
                    <x-ui.button variant="secondary" type="button" :spinner="false" x-on:click="$dispatch('open-modal', 'recap-game')">
                        <i data-lucide="share-2" stroke-width="1.5" class="size-4"></i> Export Recap Card
                    </x-ui.button>
                </div>

                <x-monthly-chart :series="$recap['distribution_series']" />
            </div>
        </section>

        {{-- KPIs --}}
        <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <x-ui.card>
                <p class="text-xs text-zinc-500">Total Time Played</p>
                <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ S::formatDuration($kpis['total_seconds']) }}</p>
                <p class="mt-1 text-xs tabular-nums text-zinc-500">{{ number_format($kpis['total_hours'], 1) }} hours</p>
            </x-ui.card>
            <x-ui.card>
                <p class="text-xs text-zinc-500">This Week</p>
                <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ S::formatDuration($kpis['this_week_seconds']) }}</p>
                <div class="mt-1">
                    @if ($delta === null)
                        <x-ui.badge>No data last week</x-ui.badge>
                    @elseif ($delta >= 0)
                        <x-ui.badge variant="success">+{{ number_format($delta, 1) }}% vs last week</x-ui.badge>
                    @else
                        <x-ui.badge variant="danger">{{ number_format($delta, 1) }}% vs last week</x-ui.badge>
                    @endif
                </div>
            </x-ui.card>
            <x-ui.card>
                <p class="text-xs text-zinc-500">Last Session</p>
                <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ $kpis['last_session'] ? S::formatDuration($kpis['last_session']['duration_seconds']) : 'None' }}</p>
            </x-ui.card>
            <x-ui.card>
                <p class="text-xs text-zinc-500">Last Opened</p>
                <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ $kpis['last_opened_at']?->diffForHumans(short: true) ?? 'Never' }}</p>
                <p class="mt-1 truncate text-xs tabular-nums text-zinc-500">{{ $kpis['last_opened_at']?->format('M j, H:i') }}</p>
            </x-ui.card>
            <x-ui.card>
                <p class="text-xs text-zinc-500">Sessions</p>
                <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ number_format($kpis['total_sessions']) }}</p>
                <p class="mt-1 truncate text-xs tabular-nums text-zinc-500">Avg {{ S::formatDuration($kpis['avg_session_seconds']) }}</p>
            </x-ui.card>
        </section>

        {{-- Trend --}}
        <div x-data="gameTrend(@js(route('stats.series')), @js($game['id']), @js($series), @js($range))">
        <x-ui.card>
            <x-slot:header>
                <h2 class="text-sm font-semibold tracking-tight text-zinc-50">Playtime trend</h2>
                <div class="inline-flex rounded-md border border-zinc-800 p-0.5">
                    @foreach (['7d' => '7D', '30d' => '30D', '1y' => '1Y'] as $key => $label)
                        <button type="button" x-on:click="setRange('{{ $key }}')"
                                :class="range === '{{ $key }}' ? 'bg-zinc-800 text-zinc-50' : 'text-zinc-400 hover:text-zinc-100'"
                                class="rounded px-3 py-1 text-xs font-medium tabular-nums">{{ $label }}</button>
                    @endforeach
                </div>
            </x-slot:header>
            <div class="h-96"><canvas x-ref="canvas" aria-label="Playtime trend"></canvas></div>
        </x-ui.card>
        </div>

        {{-- Sessions table --}}
        <x-ui.card :padded="false">
            <x-slot:header><h2 class="text-sm font-semibold tracking-tight text-zinc-50">Sessions</h2><span class="text-xs tabular-nums text-zinc-500">{{ number_format($sessions->total()) }} recorded</span></x-slot:header>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm tabular-nums">
                    <thead>
                        <tr class="border-b border-zinc-800 text-xs text-zinc-500">
                            <th class="px-6 py-3 font-medium">Date</th>
                            <th class="px-6 py-3 font-medium">Start → End</th>
                            <th class="px-6 py-3 text-right font-medium">Duration</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800">
                        @forelse ($sessions as $session)
                            @php
                                $start = $session->started_at->copy()->setTimezone($timezone);
                                $end = $session->ended_at->copy()->setTimezone($timezone);
                            @endphp
                            <tr>
                                <td class="whitespace-nowrap px-6 py-3 text-zinc-100">{{ $start->format('D, M j Y') }}</td>
                                <td class="whitespace-nowrap px-6 py-3 text-zinc-400">{{ $start->format('H:i') }} → {{ $end->format('H:i') }}@if (! $start->isSameDay($end)) <span class="text-xs text-zinc-600">+1d</span>@endif</td>
                                <td class="whitespace-nowrap px-6 py-3 text-right text-zinc-100">{{ S::formatDuration($session->duration_seconds) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-6 py-8 text-center text-zinc-500">No sessions recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($sessions->hasPages())
                <x-slot:footer>
                    <div class="flex items-center justify-between gap-4 text-xs tabular-nums text-zinc-500">
                        <span>Page {{ $sessions->currentPage() }} of {{ $sessions->lastPage() }}</span>
                        <div class="flex gap-2">
                            @if ($sessions->onFirstPage())
                                <x-ui.button variant="secondary" size="sm" type="button" :spinner="false" disabled>Previous</x-ui.button>
                            @else
                                <x-ui.button variant="secondary" size="sm" :href="$sessions->previousPageUrl()">Previous</x-ui.button>
                            @endif
                            @if ($sessions->hasMorePages())
                                <x-ui.button variant="secondary" size="sm" :href="$sessions->nextPageUrl()">Next</x-ui.button>
                            @else
                                <x-ui.button variant="secondary" size="sm" type="button" :spinner="false" disabled>Next</x-ui.button>
                            @endif
                        </div>
                    </div>
                </x-slot:footer>
            @endif
        </x-ui.card>
    </div>

    <x-recap-modal name="recap-game" :url="route('games.recap', $game['slug'])" initial="year" :filename="$game['slug'].'-recap'" />
@endsection

@push('scripts')
<script>
    setGameColors([@js($game['id'])]);
    document.addEventListener('alpine:init', () => {
        Alpine.data('gameTrend', (url, gameId, initial, range) => { let chart; return ({
            url, gameId, range,
            init() { chart = groupedChart(this.$refs.canvas, initial); },
            async setRange(r) {
                this.range = r;
                const res = await fetch(`${this.url}?range=${r}&game_id=${this.gameId}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) return;
                const d = await res.json();
                chart.destroy();
                chart = groupedChart(this.$refs.canvas, d);
            },
        }); });
    });
</script>
@endpush
