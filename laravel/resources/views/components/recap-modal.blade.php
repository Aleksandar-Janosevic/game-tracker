@props(['url', 'name' => 'recap', 'periods' => ['week', 'month', 'year', 'all'], 'initial' => 'month', 'filename' => 'recap', 'games' => []])
{{--
    Export Recap Card modal: pick a period (and, when $games is given, one game or all games), preview the
    card and download it as a PNG. Fetches compileRecap() JSON from $url?period=...&game_id=... and renders a
    fixed-size poster (#recap-poster-{name}) that html-to-image turns into a PNG entirely in the browser.
    Open with: window.dispatchEvent(new CustomEvent('recap-open', { detail: '{name}' }))
--}}
@php
    $labels = ['week' => 'Week', 'month' => 'Month', 'year' => 'Year', 'all' => 'All time'];
@endphp

<x-modal :id="$name" title="Export recap card" separator box-class="max-w-4xl" without-trap-focus>
    <div x-data="recapCard(@js($url), @js($initial), @js($filename), @js($name))"
         x-on:recap-open.window="if ($event.detail === @js($name)) { $root.closest('dialog').showModal(); load() }"
         class="space-y-4">

        <div class="flex flex-wrap items-end justify-between gap-4">
            <div class="flex flex-wrap items-end gap-3">
                <div class="join" role="tablist">
                    @foreach ($periods as $p)
                        <button type="button" x-on:click="period = '{{ $p }}'; load()"
                                :class="period === '{{ $p }}' ? 'btn-primary' : 'btn-ghost border-base-300'"
                                class="btn btn-sm join-item">{{ $labels[$p] ?? $p }}</button>
                    @endforeach
                </div>
                @if (count($games))
                    <div class="w-56">
                        <x-select :options="$games" placeholder="All games" placeholder-value="" x-model="gameId" x-on:change="load()" class="select-sm" aria-label="Game" />
                    </div>
                @endif
            </div>
            <x-button icon="o-photo" class="btn-primary btn-sm" x-on:click="download()" x-bind:disabled="!data || busy">
                <span x-text="busy ? 'Rendering...' : 'Download PNG'">Download PNG</span>
            </x-button>
        </div>

        <p x-show="error" x-cloak x-text="error" class="text-xs text-error"></p>
        <p x-show="loading" x-cloak class="flex items-center gap-2 text-xs text-base-content/60"><span class="loading loading-spinner loading-xs"></span> Loading recap...</p>

        {{-- The poster: 600px wide so the PNG looks the same everywhere. Images come from the same-origin /art proxy, so html-to-image can read them. --}}
        <div class="overflow-x-auto">
            <template x-if="data && data.scope !== 'game'">
                <div :id="'recap-poster-' + name" class="relative mx-auto w-[600px] shrink-0 overflow-hidden border border-zinc-800 bg-zinc-950 text-zinc-50" style="font-family: Inter, ui-sans-serif, system-ui, sans-serif;">

                    {{-- Blurred collage background --}}
                    <div class="absolute inset-0 overflow-hidden bg-zinc-900">
                        <template x-if="collage().length && data.scope === 'game'">
                            <img :src="collage()[0]" alt="" class="absolute -inset-4 h-[calc(100%+2rem)] w-[calc(100%+2rem)] max-w-none object-cover opacity-80" style="filter: blur(4px);">
                        </template>
                        <template x-if="collage().length && data.scope !== 'game'">
                            <div class="absolute -inset-4 grid grid-cols-4 gap-2" style="filter: blur(4px);">
                                <template x-for="(src, i) in collage()" :key="i">
                                    <img :src="src" alt="" class="aspect-[2/3] w-full object-cover opacity-80">
                                </template>
                            </div>
                        </template>
                        <template x-if="!collage().length">
                            <svg class="absolute inset-0 h-full w-full text-zinc-800" viewBox="0 0 600 640" preserveAspectRatio="xMidYMid slice" fill="none" stroke="currentColor" stroke-width="1">
                                <path d="M0 640 L320 0 M80 640 L400 0 M160 640 L480 0 M240 640 L560 0 M320 640 L640 0 M400 640 L720 0"/>
                                <circle cx="470" cy="120" r="90"/><circle cx="470" cy="120" r="48"/>
                            </svg>
                        </template>
                        <div class="absolute inset-0 bg-zinc-950/55"></div>
                    </div>

                    <div class="relative p-8">
                        {{-- Title + headline number --}}
                        <div class="flex items-start justify-between gap-6">
                            <div class="min-w-0 pt-2">
                                <p class="truncate text-lg font-semibold tracking-tight text-emerald-500" x-text="ownerLabel()"></p>
                                <h3 class="mt-1 text-3xl font-bold uppercase leading-tight tracking-tight text-zinc-50" x-text="titleText()"></h3>
                                <p class="mt-2 truncate text-xs text-zinc-400" x-text="data.first_played_label || 'No sessions yet'"></p>
                            </div>
                            <div class="shrink-0 text-center">
                                <p class="text-7xl font-bold leading-none tracking-tight tabular-nums text-zinc-50" x-text="headline().value"></p>
                                <p class="mt-2 text-sm font-medium text-zinc-300" x-text="headline().label"></p>
                            </div>
                        </div>

                        {{-- Stat tiles --}}
                        <div class="mt-8 grid grid-cols-4 gap-3">
                            <template x-for="t in tiles()" :key="t.label">
                                <div class="min-w-0 rounded border border-zinc-700/60 bg-zinc-950/60 px-2 py-5 text-center">
                                    <p class="truncate text-3xl font-bold tracking-tight tabular-nums text-zinc-50" x-text="t.value"></p>
                                    <p class="mt-1 truncate text-xs text-zinc-400" x-text="t.label"></p>
                                </div>
                            </template>
                        </div>

                        {{-- All games: top 5 covers with % badges --}}
                        <template x-if="data.scope === 'all_games' && data.top_games.length">
                            <div class="mt-8">
                                <p class="text-center text-xs font-semibold text-zinc-200">Most played games</p>
                                <p class="text-center text-[10px] uppercase tracking-widest text-zinc-500">by % of playtime</p>
                                <div class="mt-4 grid grid-cols-5 gap-3">
                                    <template x-for="g in data.top_games" :key="g.game_id">
                                        <div class="min-w-0 text-center">
                                            <div class="aspect-[2/3] w-full overflow-hidden border border-zinc-700 bg-zinc-900">
                                                <template x-if="g.cover_art_url"><img :src="g.cover_art_url" alt="" class="h-full w-full object-cover"></template>
                                                <template x-if="!g.cover_art_url"><div class="flex h-full items-center justify-center p-1 text-[10px] text-zinc-500" x-text="g.title"></div></template>
                                            </div>
                                            <span class="mt-2 inline-block rounded-sm bg-zinc-100 px-2 py-0.5 text-xs font-semibold tabular-nums text-zinc-950"><span x-text="fmtPercent(g.share_percent)"></span>%</span>
                                            <p class="mt-1 truncate text-[10px] text-zinc-400" x-text="g.title"></p>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>

                        {{-- Single game: playtime distribution --}}
                        <template x-if="data.scope === 'game'">
                            <div class="mt-8">
                                <p class="mb-3 text-xs font-medium text-zinc-300" x-text="distTitle()"></p>
                                <div class="flex h-28 items-end gap-1">
                                    <template x-for="b in data.distribution_series" :key="b.index">
                                        <div class="flex h-full min-w-0 flex-1 items-end">
                                            <div class="w-full rounded-t-sm" :class="b.is_peak ? 'bg-emerald-500' : 'bg-zinc-600'" :style="'height:' + barHeight(b) + '%'"></div>
                                        </div>
                                    </template>
                                </div>
                                <div class="mt-2 flex gap-1">
                                    <template x-for="b in data.distribution_series" :key="'l' + b.index">
                                        <span class="flex min-w-0 flex-1 justify-center text-[10px] tabular-nums text-zinc-400"><span class="whitespace-nowrap" x-text="axisLabel(b)"></span></span>
                                    </template>
                                </div>
                            </div>
                        </template>

                        <div class="mt-8 flex items-center justify-between gap-4 text-[10px] uppercase tracking-widest text-zinc-500">
                            <span>{{ config('app.name') }}</span>
                            <span class="tabular-nums" x-text="data.share_basis === 'year' ? 'share of this year' : (data.share_basis === 'period' ? 'share of period' : 'share of all time')"></span>
                        </div>
                    </div>
                </div>
            </template>

            {{-- Single game poster: hero art background, title and stat strip top right, monthly share chart below --}}
            <template x-if="data && data.scope === 'game'">
                <div :id="'recap-poster-' + name" class="relative mx-auto w-[720px] shrink-0 overflow-hidden border border-zinc-800 bg-zinc-950 text-zinc-50" style="font-family: Inter, ui-sans-serif, system-ui, sans-serif;">
                    <div class="absolute inset-0 overflow-hidden bg-zinc-900">
                        <template x-if="data.hero_art_url">
                            <img :src="data.hero_art_url" alt="" class="absolute inset-0 h-full w-full object-cover">
                        </template>
                        <template x-if="!data.hero_art_url">
                            <svg class="absolute inset-0 h-full w-full text-zinc-800" viewBox="0 0 720 460" preserveAspectRatio="xMidYMid slice" fill="none" stroke="currentColor" stroke-width="1">
                                <path d="M0 460 L260 0 M90 460 L350 0 M180 460 L440 0 M270 460 L530 0 M360 460 L620 0 M450 460 L710 0"/>
                                <circle cx="560" cy="110" r="90"/><circle cx="560" cy="110" r="48"/>
                            </svg>
                        </template>
                        <div class="absolute inset-0 bg-zinc-950/60"></div>
                    </div>

                    <div class="relative px-8 pb-6 pt-8">
                        <div class="text-right">
                            <h3 class="text-5xl font-bold leading-tight tracking-tight text-zinc-50" x-text="data.game.title"></h3>
                            <p class="mt-1 text-xs uppercase tracking-widest text-emerald-500" x-text="data.period_label"></p>
                        </div>

                        <div class="mt-6 flex items-start justify-end gap-8 tabular-nums">
                            <div class="text-center"><p class="text-4xl font-bold" x-text="fmtPercent(data.share_of_total_percent) + '%'"></p><p class="text-xs text-zinc-300">of Total Playtime</p></div>
                            <div class="text-center"><p class="text-4xl font-bold" x-text="data.sessions_played"></p><p class="text-xs text-zinc-300">Sessions Played</p></div>
                            <div class="text-center"><p class="text-4xl font-bold" x-text="data.longest_day_streak"></p><p class="text-xs text-zinc-300">Day Streak</p></div>
                            <div class="flex max-w-[8rem] flex-col items-center text-center text-xs text-zinc-300">
                            <div class="flex h-10 items-center justify-center">
                           <svg viewBox="0 0 24 24" class="size-8 text-zinc-50" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 6v6h4.5"/></svg>
                           </div>
                           <span x-text="data.first_played_label || 'No sessions yet'"></span>
                       </div>
                  </div>
                       

                        <p class="mt-6 text-sm text-zinc-200" x-text="milestoneText()"></p>

                        <div class="mt-3 flex gap-2">
                            <div class="relative h-48 w-10 shrink-0">
                                <template x-for="t in ticks()" :key="t">
                                    <span class="absolute right-0 translate-y-1/2 text-xs tabular-nums text-zinc-200" :style="'bottom:' + (t / niceMax() * 100) + '%'" x-text="t + '%'"></span>
                                </template>
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="relative h-48 border-b border-l border-zinc-500">
                                    <template x-for="t in ticks().filter(t => t > 0)" :key="'g' + t">
                                        <div class="absolute inset-x-0 border-t border-zinc-500/70" :style="'bottom:' + (t / niceMax() * 100) + '%'"></div>
                                    </template>
                                    <div class="absolute inset-0 flex items-end gap-2 px-2">
                                        <template x-for="b in data.distribution_series" :key="b.index">
                                            <div class="flex h-full min-w-0 flex-1 items-end">
                                                <div class="w-full rounded-t-sm bg-emerald-500" :style="'height:' + (b.percent > 0 ? Math.max(1, b.percent / niceMax() * 100) : 0) + '%'"></div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                                <div class="mt-2 flex gap-2 px-2">
                                    <template x-for="b in data.distribution_series" :key="'m' + b.index">
                                        <span class="flex min-w-0 flex-1 justify-center text-xs tabular-nums text-zinc-300"><span class="whitespace-nowrap" x-text="monthLabel(b)"></span></span>
                                    </template>
                                </div>
                            </div>
                        </div>

                        <div class="mt-6 flex items-center justify-between gap-4 text-[10px] uppercase tracking-widest text-zinc-400">
                            <span>{{ config('app.name') }}</span>
                            <span x-text="data.share_basis === 'period' ? 'share of playtime by ' + (data.period === 'week' ? 'day' : (data.period === 'month' ? 'day' : 'month')) : ''"></span>
                        </div>
                    </div>
                </div>
            </template>
        </div>

        {{-- Not part of the PNG: every game played in this period, side by side. Click one for its stats. --}}
        <template x-if="data && data.scope === 'all_games' && data.games.length">
            <div class="space-y-3 border-t border-base-300 pt-4">
                <p class="text-xs font-medium text-base-content/60">
                    <span x-text="data.games.length === 1 ? '1 game' : data.games.length + ' games'"></span> played in <span x-text="data.period_label"></span>. Click one to see its stats.
                </p>
                <div class="flex gap-3 overflow-x-auto pb-2">
                    <template x-for="g in data.games" :key="g.game_id">
                        <a :href="g.url" class="group block w-28 shrink-0" :title="g.title + ': ' + fmtPercent(g.share_percent) + '% of this period'">
                            <div class="relative aspect-[2/3] overflow-hidden rounded-box border border-base-300 bg-base-200 transition-colors group-hover:border-primary">
                                <template x-if="g.cover_art_url"><img :src="g.cover_art_url" alt="" loading="lazy" class="h-full w-full object-cover"></template>
                                <template x-if="!g.cover_art_url"><div class="flex h-full items-center justify-center p-2 text-center text-xs text-base-content/40" x-text="g.title"></div></template>
                                <span class="badge badge-primary badge-sm absolute bottom-1 left-1 tabular-nums" x-text="fmtPercent(g.share_percent) + '%'"></span>
                            </div>
                            <p class="mt-1 truncate text-xs group-hover:text-primary" x-text="g.title"></p>
                            <p class="truncate text-[10px] tabular-nums text-base-content/50" x-text="hoursText(g.hours) + ' · ' + g.sessions + (g.sessions === 1 ? ' session' : ' sessions')"></p>
                        </a>
                    </template>
                </div>
            </div>
        </template>

    </div>
</x-modal>

@once
    @push('scripts')
        <script>
            document.addEventListener('alpine:init', () => {
                Alpine.data('recapCard', (url, initial, filename, name) => ({
                    url, name, period: initial, gameId: '', filename, data: null, loading: false, busy: false, error: '',
                    async load() {
                        this.loading = true; this.error = '';
                        try {
                            const q = new URLSearchParams({ period: this.period });
                            if (this.gameId) q.set('game_id', this.gameId);
                            const res = await fetch(`${this.url}?${q}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                            if (!res.ok) throw new Error('Could not load the recap.');
                            this.data = await res.json();
                        } catch (e) { this.error = e.message; }
                        this.loading = false;
                    },
                    niceMax() { const m = Math.max(0, ...this.data.distribution_series.map(b => b.percent)); return Math.max(20, Math.ceil(m / 20) * 20); },
                    ticks() { const n = this.niceMax(); return [0, 1, 2, 3, 4].map(i => n * i / 4).map(t => Number.isInteger(t) ? t : Number(t.toFixed(1))); },
                    monthLabel(b) { return this.data.distribution_series.length > 12 ? (b.index === 1 || b.index % 5 === 0 ? b.label : '') : b.label.slice(0, 3); },
                    milestoneText() {
                        const d = this.data;
                        if (!d.first_played_at) return '';
                        const when = new Date(d.first_played_at);
                        return 'You first played this game in ' + when.toLocaleString('en', { month: 'long', year: 'numeric' }) + '.';
                    },
                    ownerLabel() {
                        const n = (this.data.user_name || '').trim().split(/\s+/)[0] || 'Your';
                        return this.data.user_name ? (n.endsWith('s') ? n + "'" : n + "'s") : 'Your';
                    },
                    titleText() { return this.data.scope === 'game' && this.data.game ? this.data.game.title : this.data.period_label + ' recap'; },
                    collage() {
                        const d = this.data;
                        const srcs = d.scope === 'game' ? [d.hero_art_url || d.cover_art_url].filter(Boolean) : d.collage.map(c => c.art_url);
                        if (!srcs.length) return [];
                        if (d.scope === 'game') return Array.from({ length: 8 }, () => srcs[0]);
                        return Array.from({ length: 12 }, (_, i) => srcs[i % srcs.length]);
                    },
                    hoursNum() { return Number(this.data.total_hours || 0); },
                    headline() {
                        return this.data.scope === 'game'
                            ? { value: this.hoursText(this.data.total_hours).replace('h', ''), label: 'Hours Played' }
                            : { value: this.hoursText(this.data.total_hours).replace('h', ''), label: 'Hours Played' };
                    },
                    tiles() {
                        const d = this.data;
                        if (d.scope === 'game') return [
                            { label: 'Sessions', value: d.sessions_played },
                            { label: 'Day Streak', value: d.longest_day_streak },
                            { label: 'Share', value: this.fmtPercent(d.share_of_total_percent) + '%' },
                            { label: 'Avg Session', value: d.sessions_played ? this.hoursText(d.total_hours / d.sessions_played) : '0h' },
                        ];
                        return [
                            { label: 'Games Played', value: d.games_played },
                            { label: 'Day Streak', value: d.longest_day_streak },
                            { label: 'Sessions', value: d.sessions_played },
                            { label: 'New Games', value: d.new_games },
                        ];
                    },
                    fmtPercent(v) { return Number(v || 0).toFixed(Number(v) % 1 === 0 ? 0 : 1); },
                    hoursText(h) { h = Number(h || 0); return (h >= 10 ? Math.round(h) : h.toFixed(1)) + 'h'; },
                    barHeight(b) {
                        const max = Math.max(...this.data.distribution_series.map(x => x.percent), 0);
                        return max > 0 && b.percent > 0 ? Math.max(4, (b.percent / max) * 100) : 2;
                    },
                    distTitle() { return { week: 'Playtime by weekday', month: 'Playtime by day of month', year: 'Playtime by month', all: 'Playtime by month' }[this.data.period]; },
                    axisLabel(b) {
                        const n = this.data.distribution_series.length;
                        if (n > 12) return (b.index === 1 || b.index % 5 === 0) ? b.label : '';
                        return n === 12 ? b.label.charAt(0) : b.label.slice(0, 3);
                    },
                    async download() {
                        const el = document.getElementById('recap-poster-' + this.name);
                        if (!el || !window.htmlToImage) { this.error = 'PNG export is unavailable.'; return; }
                        this.busy = true; this.error = '';
                        // Alpine's directive attributes (:class, x-on:click, @click) are not valid XML names, which
                        // makes html-to-image's SVG serialisation fail. Export an attribute-clean copy instead.
                        const holder = document.createElement('div');
                        holder.style.cssText = 'position:fixed;left:-10000px;top:0;pointer-events:none;';
                        const clone = el.cloneNode(true);
                        clone.removeAttribute('id');
                        [clone, ...clone.querySelectorAll('*')].forEach((n) => {
                            [...n.attributes].forEach((a) => { if (/[:@]/.test(a.name) || a.name.startsWith('x-')) n.removeAttribute(a.name); });
                        });
                        holder.appendChild(clone);
                        document.body.appendChild(holder);
                        try {
                            const opts = { pixelRatio: 2, cacheBust: true, backgroundColor: '#09090b' };
                            let dataUrl;
                            try {
                                dataUrl = await htmlToImage.toPng(clone, opts);
                            } catch (first) {
                                // A blocked web-font stylesheet or an artwork host without CORS headers can break the first
                                // attempt; retry without font embedding, then without remote images, before giving up.
                                try { dataUrl = await htmlToImage.toPng(clone, { ...opts, skipFonts: true }); }
                                catch (second) {
                                    dataUrl = await htmlToImage.toPng(clone, { ...opts, skipFonts: true, filter: (n) => n.tagName !== 'IMG' });
                                }
                            }
                            const a = document.createElement('a');
                            a.download = `${this.filename}${this.data.scope === 'game' && this.gameId ? '-' + this.data.game.slug : ''}-${this.period}.png`;
                            a.href = dataUrl;
                            a.click();
                        } catch (e) { console.error('recap png failed', e); this.error = 'Could not render the PNG. Try again.'; }
                        holder.remove();
                        this.busy = false;
                    },
                }));
            });
        </script>
    @endpush
@endonce
