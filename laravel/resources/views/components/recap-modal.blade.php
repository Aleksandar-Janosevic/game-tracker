@props(['url', 'name' => 'recap', 'periods' => ['week', 'month', 'year', 'all'], 'initial' => 'month', 'filename' => 'recap'])
{{--
    Export Recap Card modal. Fetches compileRecap() JSON from $url?period=... and renders a fixed-size
    poster (#recap-poster-{name}) that html-to-image turns into a PNG entirely in the browser.
    Open with: $dispatch('open-modal', '{name}')
--}}
@php
    $labels = ['week' => 'Week', 'month' => 'Month', 'year' => 'Year', 'all' => 'All time'];
    $basisText = ['period' => 'of playtime in this period', 'year' => "of this year's playtime", 'all_time' => 'of all-time playtime'];
@endphp

<x-ui.modal :name="$name" title="Recap Card" max-width="max-w-xl">
    <div x-data="recapCard(@js($url), @js($initial), @js($filename), @js($name))"
         x-on:open-modal.window="if ($event.detail === @js($name)) load()"
         class="space-y-4">

        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="inline-flex rounded-md border border-zinc-800 p-0.5" role="tablist">
                @foreach ($periods as $p)
                    <button type="button" x-on:click="period = '{{ $p }}'; load()"
                            :class="period === '{{ $p }}' ? 'bg-zinc-800 text-zinc-50' : 'text-zinc-400 hover:text-zinc-100'"
                            class="rounded px-3 py-1.5 text-xs font-medium">{{ $labels[$p] ?? $p }}</button>
                @endforeach
            </div>
            <x-ui.button variant="primary" size="sm" type="button" :spinner="false" x-on:click="download()" x-bind:disabled="!data || busy">
                <i data-lucide="image-down" stroke-width="1.5" class="size-4"></i>
                <span x-text="busy ? 'Rendering...' : 'Download PNG'">Download PNG</span>
            </x-ui.button>
        </div>

        <p x-show="error" x-cloak x-text="error" class="text-xs text-red-500"></p>
        <p x-show="loading" x-cloak class="text-xs text-zinc-500">Loading recap...</p>

        {{-- The poster. Fixed 480px width so the PNG looks the same everywhere. --}}
        <div class="overflow-x-auto">
            <template x-if="data">
                <div :id="'recap-poster-' + name" class="mx-auto w-[480px] shrink-0 border border-zinc-800 bg-zinc-950 text-zinc-50" style="font-family: Inter, ui-sans-serif, system-ui, sans-serif;">

                    {{-- Hero header --}}
                    <div class="relative h-44 overflow-hidden border-b border-zinc-800 bg-zinc-900">
                        <template x-if="data.hero_url">
                            <img :src="data.hero_url" crossorigin="anonymous" alt="" class="absolute inset-0 h-full w-full object-cover">
                        </template>
                        <template x-if="!data.hero_url">
                            <svg class="absolute inset-0 h-full w-full text-zinc-800" viewBox="0 0 480 176" preserveAspectRatio="xMidYMid slice" fill="none" stroke="currentColor" stroke-width="1">
                                <path d="M0 176 L176 0 M64 176 L240 0 M128 176 L304 0 M192 176 L368 0 M256 176 L432 0 M320 176 L496 0 M384 176 L560 0"/>
                                <circle cx="368" cy="64" r="48"/><circle cx="368" cy="64" r="24"/>
                            </svg>
                        </template>
                        {{-- bottom fade into the poster background --}}
                        <div class="absolute inset-x-0 bottom-0 h-24" style="background: linear-gradient(to bottom, rgba(9,9,11,0), #09090b);"></div>
                        <div class="absolute inset-x-0 bottom-0 p-6">
                            <p class="text-xs font-medium uppercase tracking-widest text-amber-500" x-text="data.period_label"></p>
                            <h3 class="mt-1 truncate text-2xl font-semibold tracking-tight text-zinc-50" x-text="data.game ? data.game.title : 'Your playtime recap'"></h3>
                        </div>
                    </div>

                    {{-- Stat strip --}}
                    <div class="grid grid-cols-3 gap-4 px-6 pt-6">
                        <div class="min-w-0">
                            <p class="text-3xl font-semibold tracking-tight tabular-nums text-zinc-50"><span x-text="fmtPercent(data.share_of_total_percent)"></span>%</p>
                            <p class="mt-1 text-xs text-zinc-500">of total playtime</p>
                        </div>
                        <div class="min-w-0">
                            <p class="text-3xl font-semibold tracking-tight tabular-nums text-zinc-50" x-text="data.sessions_played"></p>
                            <p class="mt-1 text-xs text-zinc-500">sessions played</p>
                        </div>
                        <div class="min-w-0">
                            <p class="text-3xl font-semibold tracking-tight tabular-nums text-zinc-50" x-text="data.longest_day_streak"></p>
                            <p class="mt-1 text-xs text-zinc-500">day streak</p>
                        </div>
                    </div>
                    <div class="flex items-center justify-between gap-4 px-6 pt-4 text-xs text-zinc-500">
                        <span class="truncate" x-text="data.first_played_label || 'No sessions yet'"></span>
                        <span class="shrink-0 tabular-nums" x-text="hoursText(data.total_hours) + ' played'"></span>
                    </div>

                    {{-- Distribution --}}
                    <div class="px-6 pt-6">
                        <p class="mb-3 text-xs font-medium text-zinc-400" x-text="distTitle()"></p>
                        <div class="flex h-24 items-end gap-1">
                            <template x-for="b in data.distribution_series" :key="b.index">
                                <div class="flex h-full min-w-0 flex-1 items-end">
                                    <div class="w-full rounded-t-sm" :class="b.is_peak ? 'bg-amber-500' : 'bg-zinc-700'" :style="'height:' + barHeight(b) + '%'"></div>
                                </div>
                            </template>
                        </div>
                        <div class="mt-2 flex gap-1">
                            <template x-for="b in data.distribution_series" :key="'l' + b.index">
                                <span class="flex min-w-0 flex-1 justify-center text-[10px] tabular-nums text-zinc-500"><span class="whitespace-nowrap" x-text="axisLabel(b)"></span></span>
                            </template>
                        </div>
                    </div>

                    {{-- Top games (all games scope) --}}
                    <template x-if="data.scope === 'all_games' && data.top_games.length">
                        <div class="px-6 pt-6">
                            <p class="mb-3 text-xs font-medium text-zinc-400">Top games</p>
                            <div class="grid grid-cols-3 gap-4">
                                <template x-for="g in data.top_games" :key="g.game_id">
                                    <div class="min-w-0">
                                        <div class="aspect-[2/3] w-full overflow-hidden border border-zinc-800 bg-zinc-900">
                                            <template x-if="g.cover_url"><img :src="g.cover_url" crossorigin="anonymous" alt="" class="h-full w-full object-cover"></template>
                                            <template x-if="!g.cover_url"><div class="flex h-full items-center justify-center text-xs text-zinc-600">No cover</div></template>
                                        </div>
                                        <p class="mt-2 truncate text-xs font-medium text-zinc-100" x-text="g.title"></p>
                                        <p class="truncate text-xs tabular-nums text-zinc-500"><span x-text="hoursText(g.hours)"></span> · <span x-text="fmtPercent(g.share_percent)"></span>%</p>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    <div class="flex items-center justify-between gap-4 px-6 py-6 text-[10px] uppercase tracking-widest text-zinc-600">
                        <span>{{ config('app.name') }}</span>
                        <span class="tabular-nums" x-text="data.share_basis === 'year' ? 'share of this year' : (data.share_basis === 'period' ? 'share of period' : 'share of all time')"></span>
                    </div>
                </div>
            </template>
        </div>

        <p class="text-xs text-zinc-500" x-show="data && (data.hero_url || data.cover_url)" x-cloak>
            If artwork is missing from the PNG, your browser blocked the image host's CORS headers; the card still downloads without it.
        </p>
    </div>
</x-ui.modal>

@once
    @push('head')
        <script src="https://cdn.jsdelivr.net/npm/html-to-image@1.11.11/dist/html-to-image.js"></script>
    @endpush
    @push('scripts')
        <script>
            document.addEventListener('alpine:init', () => {
                Alpine.data('recapCard', (url, initial, filename, name) => ({
                    url, name, period: initial, filename, data: null, loading: false, busy: false, error: '',
                    async load() {
                        this.loading = true; this.error = '';
                        try {
                            const res = await fetch(`${this.url}?period=${this.period}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                            if (!res.ok) throw new Error('Could not load the recap.');
                            this.data = await res.json();
                        } catch (e) { this.error = e.message; }
                        this.loading = false;
                        this.$nextTick(() => window.lucide && lucide.createIcons());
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
                            a.download = `${this.filename}-${this.period}.png`;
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
