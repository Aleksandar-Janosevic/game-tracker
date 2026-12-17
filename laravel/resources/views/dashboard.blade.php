@php
    use App\Services\StatsCompilerService as S;
    $fmtDate = fn ($d) => $d ? $d->format('M j, H:i') : 'Never';
    $delta = $kpis['week_delta_percent'];
@endphp
@extends('layouts.app', ['title' => 'Dashboard'])

@section('content')
    @include('partials.chart-setup')

    <div class="space-y-8">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0">
                <h1 class="text-xl font-semibold tracking-tight text-zinc-50">Dashboard</h1>
                <p class="mt-1 text-sm text-zinc-500">Your playtime across every game. Times shown in {{ $timezone }}.</p>
            </div>
            <x-ui.button variant="secondary" type="button" :spinner="false" x-on:click="$dispatch('open-modal', 'recap-dashboard')">
                <i data-lucide="share-2" stroke-width="1.5" class="size-4"></i> Export Recap Card
            </x-ui.button>
        </div>

        @if ($kpis['total_sessions'] === 0)
            <x-ui.empty-state icon="timer" title="No playtime yet" description="Download the tracker, paste in an API token, and your sessions will show up here.">
                <x-slot:action>
                    <x-ui.button variant="primary" type="button" :spinner="false" x-on:click="$dispatch('open-modal', 'tracker-setup')">Tracker Setup</x-ui.button>
                </x-slot:action>
            </x-ui.empty-state>
        @endif

        {{-- KPI row --}}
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
                @if ($kpis['last_session'])
                    <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ S::formatDuration($kpis['last_session']['duration_seconds']) }}</p>
                    <p class="mt-1 truncate text-xs text-zinc-500">{{ $kpis['last_session']['game']['title'] }}</p>
                @else
                    <p class="mt-2 text-2xl font-semibold tracking-tight text-zinc-600">None</p>
                @endif
            </x-ui.card>

            <x-ui.card>
                <p class="text-xs text-zinc-500">Last Opened</p>
                <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ $kpis['last_opened_at'] ? $kpis['last_opened_at']->diffForHumans(short: true) : 'Never' }}</p>
                <p class="mt-1 truncate text-xs tabular-nums text-zinc-500">{{ $fmtDate($kpis['last_opened_at']) }}</p>
            </x-ui.card>

            <x-ui.card>
                <p class="text-xs text-zinc-500">Total Sessions</p>
                <p class="mt-2 truncate text-2xl font-semibold tracking-tight tabular-nums text-zinc-50">{{ number_format($kpis['total_sessions']) }}</p>
                <p class="mt-1 truncate text-xs tabular-nums text-zinc-500">Avg {{ S::formatDuration($kpis['avg_session_seconds']) }} per session</p>
            </x-ui.card>
        </section>

        {{-- Charts --}}
        <section class="grid grid-cols-1 gap-6 lg:grid-cols-3"
                 x-data="seriesChart(@js(route('stats.series')), @js($series), @js($range))">
            <x-ui.card class="lg:col-span-3">
                <x-slot:header>
                    <h2 class="text-sm font-semibold tracking-tight text-zinc-50">Playtime</h2>
                    <div class="inline-flex rounded-md border border-zinc-800 p-0.5">
                        @foreach (['7d' => '7D', '30d' => '30D', '1y' => '1Y'] as $key => $label)
                            <button type="button" x-on:click="setRange('{{ $key }}')"
                                    :class="range === '{{ $key }}' ? 'bg-zinc-800 text-zinc-50' : 'text-zinc-400 hover:text-zinc-100'"
                                    class="rounded px-3 py-1 text-xs font-medium tabular-nums">{{ $label }}</button>
                        @endforeach
                    </div>
                </x-slot:header>
                <div class="h-64"><canvas x-ref="canvas" aria-label="Playtime over time"></canvas></div>
            </x-ui.card>

            <x-ui.card class="lg:col-span-2">
                <x-slot:header><h2 class="text-sm font-semibold tracking-tight text-zinc-50">Top games</h2></x-slot:header>
                @if (count($top_games))
                    <div class="h-64"><canvas id="top-games-chart" aria-label="Top games by hours"></canvas></div>
                @else
                    <p class="py-16 text-center text-sm text-zinc-500">No games yet.</p>
                @endif
            </x-ui.card>

            <x-ui.card>
                <x-slot:header><h2 class="text-sm font-semibold tracking-tight text-zinc-50">Time of day</h2></x-slot:header>
                <div class="h-64"><canvas id="hourly-chart" aria-label="Playtime by hour"></canvas></div>
            </x-ui.card>
        </section>

        {{-- Library --}}
        <section class="space-y-4">
            <h2 class="text-sm font-semibold tracking-tight text-zinc-50">Game library</h2>
            @if (count($library))
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
                    @foreach ($library as $item)
                        @php $g = $item['game']; @endphp
                        <a href="{{ route('games.show', $g['slug']) }}" class="group flex min-w-0 flex-col overflow-hidden rounded-lg border border-zinc-800 bg-zinc-900 transition-colors hover:border-zinc-600">
                            <div class="aspect-[2/3] w-full overflow-hidden border-b border-zinc-800 bg-zinc-950">
                                @if ($g['cover_url'])
                                    <img src="{{ $g['cover_url'] }}" alt="" loading="lazy" class="h-full w-full object-cover">
                                @else
                                    <div class="flex h-full flex-col items-center justify-center gap-2 p-4 text-zinc-600">
                                        <i data-lucide="gamepad-2" stroke-width="1.5" class="size-8"></i>
                                        <span class="line-clamp-2 text-center text-xs">{{ $g['title'] }}</span>
                                    </div>
                                @endif
                            </div>
                            <div class="space-y-1 p-4">
                                <p class="line-clamp-1 text-sm font-medium tracking-tight text-zinc-50">{{ $g['title'] }}</p>
                                <dl class="space-y-0.5 text-xs tabular-nums text-zinc-500">
                                    <div class="flex justify-between gap-2"><dt>Total</dt><dd class="text-zinc-300">{{ number_format($item['total_hours'], 1) }}h</dd></div>
                                    <div class="flex justify-between gap-2"><dt>This week</dt><dd class="text-zinc-300">{{ S::formatDuration($item['this_week_seconds']) }}</dd></div>
                                    <div class="flex justify-between gap-2"><dt>Last session</dt><dd class="text-zinc-300">{{ S::formatDuration($item['last_session_seconds']) }}</dd></div>
                                    <div class="flex justify-between gap-2"><dt>Last opened</dt><dd class="truncate text-zinc-300">{{ $item['last_opened_at']?->diffForHumans(short: true) ?? 'Never' }}</dd></div>
                                </dl>
                            </div>
                        </a>
                    @endforeach
                </div>
            @else
                <x-ui.empty-state icon="library" title="Your library is empty" description="Games appear here after the tracker records their first session." />
            @endif
        </section>

        {{-- On-demand report --}}
        <div x-data="reportPanel(@js(route('reports.compile')), @js(route('reports.export')))">
        <x-ui.card>
            <x-slot:header>
                <h2 class="text-sm font-semibold tracking-tight text-zinc-50">Compile playing data</h2>
            </x-slot:header>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div><x-ui.label for="report-from">From</x-ui.label><x-ui.input id="report-from" type="date" x-model="from" class="tabular-nums" /></div>
                <div><x-ui.label for="report-to">To</x-ui.label><x-ui.input id="report-to" type="date" x-model="to" class="tabular-nums" /></div>
                <div class="min-w-0">
                    <x-ui.label for="report-game">Game</x-ui.label>
                    <select id="report-game" x-model="gameId" class="block h-10 w-full truncate rounded-md border border-zinc-800 bg-zinc-950 px-3 text-sm text-zinc-100 focus:border-amber-500 focus:outline-none focus:ring-2 focus:ring-amber-500/40">
                        <option value="">All games</option>
                        @foreach ($library as $item)
                            <option value="{{ $item['game']['id'] }}">{{ $item['game']['title'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex items-end">
                    <x-ui.button variant="primary" type="button" :spinner="false" class="w-full" x-on:click="compile()">Compile</x-ui.button>
                </div>
            </div>

            <p x-show="error" x-cloak x-text="error" class="mt-4 text-xs text-red-500"></p>

            <div x-show="result" x-cloak class="mt-6 space-y-4 border-t border-zinc-800 pt-6">
                <dl class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                    <template x-for="s in stats()" :key="s.label">
                        <div class="min-w-0">
                            <dt class="text-xs text-zinc-500" x-text="s.label"></dt>
                            <dd class="mt-1 truncate text-lg font-semibold tracking-tight tabular-nums text-zinc-50" x-text="s.value"></dd>
                        </div>
                    </template>
                </dl>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button variant="secondary" size="sm" type="button" :spinner="false" x-on:click="exportAs('csv')"><i data-lucide="file-spreadsheet" stroke-width="1.5" class="size-4"></i> Export CSV</x-ui.button>
                    <x-ui.button variant="secondary" size="sm" type="button" :spinner="false" x-on:click="exportAs('json')"><i data-lucide="braces" stroke-width="1.5" class="size-4"></i> Export JSON</x-ui.button>
                </div>
            </div>
        </x-ui.card>
        </div>
    </div>

    <x-recap-modal name="recap-dashboard" :url="route('recap')" initial="month" filename="recap" />
@endsection

@push('scripts')
<script>
    const dur = (s) => { s = Number(s || 0); if (s <= 0) return '0m'; if (s < 60) return '<1m'; const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60); return h > 0 ? `${h}h ${m}m` : `${m}m`; };

    document.addEventListener('alpine:init', () => {
        Alpine.data('seriesChart', (url, initial, range) => { let chart; return ({
            url, range,
            init() { chart = barChart(this.$refs.canvas, initial.points.map(p => p.label), initial.points.map(p => p.hours)); },
            async setRange(r) {
                this.range = r;
                const res = await fetch(`${this.url}?range=${r}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) return;
                const d = await res.json();
                chart.data.labels = d.points.map(p => p.label);
                chart.data.datasets[0].data = d.points.map(p => p.hours);
                chart.update();
            },
        }); });

        Alpine.data('reportPanel', (compileUrl, exportUrl) => ({
            compileUrl, exportUrl, from: '', to: '', gameId: '', result: null, error: '',
            query() { const p = new URLSearchParams(); if (this.from) p.set('from', this.from); if (this.to) p.set('to', this.to); if (this.gameId) p.set('game_id', this.gameId); return p; },
            async compile() {
                this.error = '';
                const res = await fetch(`${this.compileUrl}?${this.query()}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) { this.result = null; this.error = res.status === 422 ? 'Check the dates: "From" must not be after "To".' : 'Could not compile the report.'; return; }
                this.result = await res.json();
            },
            stats() {
                if (!this.result) return [];
                const s = this.result.summary;
                return [
                    { label: 'Total time', value: dur(s.total_seconds) },
                    { label: 'Sessions', value: s.sessions },
                    { label: 'Avg session', value: dur(s.avg_session_seconds) },
                    { label: 'Longest session', value: dur(s.longest_session_seconds) },
                    { label: 'Days played', value: s.days_played },
                    { label: 'Games played', value: s.games_played },
                ];
            },
            exportAs(format) { const p = this.query(); p.set('format', format); window.location = `${this.exportUrl}?${p}`; },
        }));
    });

    window.addEventListener('DOMContentLoaded', () => {
        const top = @js($top_games);
        const topEl = document.getElementById('top-games-chart');
        if (topEl) barChart(topEl, top.map(g => g.title), top.map(g => g.hours), { horizontal: true });
        const hourly = @js($hourly);
        barChart(document.getElementById('hourly-chart'), hourly.map(h => h.label), hourly.map(h => h.hours));
    });
</script>
@endpush
