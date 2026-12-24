@extends('layouts.app', ['title' => 'Game library'])

@section('content')
    @include('partials.chart-setup')
    @include('partials.session-editor-setup')

    <x-header title="Game library" subtitle="Click a game to see its playtime below." separator>
        <x-slot:actions>
            <x-button label="Export recap card" icon="o-share" class="btn-primary"
                      onclick="window.dispatchEvent(new CustomEvent('recap-open', { detail: 'recap-dashboard' }))" />
        </x-slot:actions>
    </x-header>

    @if (count($library))
        @php
            $covers = collect($library)->pluck('game.cover_url')->filter()->take(12)->values();
        @endphp
        <div x-data="libraryPanel(@js(request('game')))" x-on:click="followPanelLink($event)" x-on:sessions-changed="reload()">
            {{-- Ambient backdrop: your own covers, blurred and dimmed; swaps to the open game's art. --}}
            <div class="pointer-events-none fixed inset-0 -z-10 overflow-hidden" aria-hidden="true">
                @if ($covers->isNotEmpty())
                    <div class="absolute -inset-16 grid -rotate-6 grid-cols-4 gap-6 opacity-30 blur-xl transition-opacity duration-700 sm:grid-cols-6" :class="backdrop ? '!opacity-0' : ''">
                        @foreach (range(0, 35) as $i)
                            <img src="{{ $covers[$i % $covers->count()] }}" alt="" class="aspect-[2/3] w-full object-cover">
                        @endforeach
                    </div>
                @endif
                <img x-show="backdrop" x-cloak :src="backdrop" alt="" x-transition.opacity.duration.700ms class="absolute inset-0 h-full w-full scale-110 object-cover opacity-30 blur-xl">
                <div class="absolute inset-0 bg-[radial-gradient(ellipse_at_center,transparent_0%,rgba(9,9,11,0.55)_60%,rgba(9,9,11,0.9)_100%)]"></div>
            </div>

            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
                @foreach ($library as $item)
                    @php $g = $item['game']; @endphp
                    <a href="{{ route('games.show', $g['slug']) }}" data-slug="{{ $g['slug'] }}" class="group block min-w-0 transition-opacity"
                       data-panel-url="{{ route('games.panel', $g['slug']) }}" data-title="{{ $g['title'] }}"
                       data-hero="{{ $g['hero_url'] }}" data-cover="{{ $g['cover_url'] }}"
                       x-on:click.prevent="toggle($el)"
                       x-on:pointerenter="prefetch($el.dataset.panelUrl)" x-on:focus="prefetch($el.dataset.panelUrl)" x-on:touchstart.passive="prefetch($el.dataset.panelUrl)"
                       :aria-expanded="slug === @js($g['slug'])"
                       :class="slug && slug !== @js($g['slug']) ? 'opacity-60 hover:opacity-100' : ''">
                        <x-card class="h-full overflow-hidden border border-base-300 bg-base-200/80 backdrop-blur transition group-hover:border-primary group-aria-expanded:!border-primary group-aria-expanded:ring-2 group-aria-expanded:ring-primary/40 group-aria-expanded:-translate-y-1">
                            <x-slot:figure>
                                <div class="aspect-[2/3] w-full overflow-hidden bg-base-100">
                                    @if ($g['cover_url'])
                                        <img src="{{ $g['cover_url'] }}" alt="" loading="lazy" class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105">
                                    @else
                                        <div class="flex h-full flex-col items-center justify-center gap-2 p-4 text-base-content/30">
                                            <x-icon name="o-puzzle-piece" class="size-10" />
                                        </div>
                                    @endif
                                </div>
                            </x-slot:figure>
                            <p class="line-clamp-1 font-medium tracking-tight group-hover:text-primary">{{ $g['title'] }}</p>
                        </x-card>
                    </a>
                @endforeach
            </div>

            {{-- The clicked game's stats load here --}}
            <div x-show="slug" x-cloak class="mt-8 scroll-mt-24 rounded-box border border-base-300 bg-base-200/60 p-4 backdrop-blur sm:p-6" x-ref="panelBox">
                {{-- Skeleton shown the moment a cover is clicked, built from what the card already knows --}}
                <div x-show="loading" class="space-y-8" aria-busy="true" aria-label="Loading stats">
                    <div class="flex items-center justify-between gap-4">
                        <h2 class="text-xl font-bold tracking-tight" x-text="skeleton.title"></h2>
                        <x-button icon="o-x-mark" class="btn-ghost btn-sm btn-circle" x-on:click="close()" aria-label="Close" />
                    </div>
                    <section class="relative overflow-hidden rounded-lg border border-zinc-800 bg-zinc-900">
                        <img x-show="skeleton.hero" :src="skeleton.hero" alt="" class="absolute inset-0 h-full w-full object-cover">
                        <div class="absolute inset-0 bg-zinc-950/70"></div>
                        <div class="relative space-y-6 p-6">
                            <div class="flex flex-wrap items-start justify-between gap-6">
                                <div class="aspect-[2/3] w-24 shrink-0 overflow-hidden rounded-md border border-zinc-700 bg-zinc-950 sm:w-28">
                                    <img x-show="skeleton.cover" :src="skeleton.cover" alt="" class="h-full w-full object-cover">
                                </div>
                                <div class="min-w-0 flex-1 text-right">
                                    <p class="truncate text-3xl font-bold tracking-tight text-zinc-50 sm:text-5xl" x-text="skeleton.title"></p>
                                    <div class="mt-6 flex justify-end gap-8">
                                        <div class="skeleton h-12 w-24"></div><div class="skeleton h-12 w-24"></div><div class="skeleton h-12 w-24"></div>
                                    </div>
                                </div>
                            </div>
                            <div class="skeleton h-56 w-full opacity-60"></div>
                        </div>
                    </section>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                        <div class="skeleton h-20"></div><div class="skeleton h-20"></div><div class="skeleton h-20"></div><div class="skeleton h-20"></div><div class="skeleton h-20"></div>
                    </div>
                </div>
                <div x-ref="panel" x-show="!loading"></div>
            </div>
        </div>
    @else
        <div class="flex flex-col items-center gap-4 rounded-box border border-dashed border-base-300 px-6 py-16 text-center">
            <x-icon name="o-rectangle-stack" class="size-10 text-base-content/30" />
            <div>
                <p class="text-base font-semibold">Your library is empty</p>
                <p class="mt-1 text-base-content/60">Download the tracker, sign in, and your games will show up here after their first session.</p>
            </div>
            <x-button label="Tracker setup" icon="o-arrow-down-tray" class="btn-primary" onclick="document.getElementById('tracker-setup').showModal()" />
        </div>
    @endif

    <x-recap-modal name="recap-dashboard" :url="route('recap')" initial="month" filename="recap"
                   :games="collect($library)->map(fn ($i) => ['id' => $i['game']['id'], 'name' => $i['game']['title']])->values()->all()" />

    @if ($yearlyRecap)
        @include('partials.yearly-recap-banner', ['recap' => $yearlyRecap])
    @endif
@endsection

@push('scripts')
<script>
    document.addEventListener('alpine:init', () => {
        // Panels are prefetched on hover/focus and kept for a minute, so most clicks render with no wait.
        const panelCache = new Map();
        const PANEL_TTL = 60_000;
        const fetchPanel = (url) => {
            const hit = panelCache.get(url);
            if (hit && Date.now() - hit.at < PANEL_TTL) return hit.html;
            const html = fetch(url, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then((res) => { if (!res.ok) throw new Error(res.status); return res.text(); });
            panelCache.set(url, { at: Date.now(), html });
            html.catch(() => panelCache.delete(url));
            return html;
        };

        Alpine.data('libraryPanel', (initialSlug) => ({
            slug: null, backdrop: null, loading: false, skeleton: { title: '', hero: '', cover: '' }, token: 0, url: null,
            init() {
                const cards = [...this.$el.querySelectorAll('a[data-slug]')];
                if (initialSlug) {
                    const card = cards.find(a => a.dataset.slug === initialSlug);
                    card && this.$nextTick(() => this.toggle(card, false));
                }
                // Warm the most played games while the browser is idle.
                const idle = window.requestIdleCallback || ((fn) => setTimeout(fn, 800));
                idle(() => cards.slice(0, 4).forEach((a, i) => setTimeout(() => this.prefetch(a.dataset.panelUrl), i * 250)));
            },
            prefetch(url) { if (url) fetchPanel(url); },
            toggle(card, scroll = true) {
                const d = card.dataset;
                if (this.slug === d.slug) return this.close();
                this.slug = d.slug;
                this.backdrop = d.hero || d.cover || null;
                this.skeleton = { title: d.title, hero: d.hero, cover: d.cover };
                history.replaceState(null, '', '?game=' + encodeURIComponent(d.slug));
                this.load(d.panelUrl, scroll);
            },
            close() {
                this.token++;
                this.slug = null; this.backdrop = null; this.loading = false; this.$refs.panel.innerHTML = '';
                history.replaceState(null, '', location.pathname);
            },
            // A session was edited or deleted: every cached panel can show old numbers.
            reload() {
                panelCache.clear();
                this.load(this.url, false, true);
            },
            async load(url, scroll = false, quiet = false) {
                const token = ++this.token;
                this.url = url;
                const pending = fetchPanel(url);
                // Only flash the skeleton if the HTML is not already here.
                let ready = false;
                pending.then(() => ready = true, () => ready = true);
                await Promise.resolve();
                if (!ready && !quiet) this.loading = true;
                if (scroll) this.$nextTick(() => this.$refs.panelBox.scrollIntoView({ behavior: 'smooth', block: 'start' }));
                try {
                    const html = await pending;
                    if (token !== this.token) return;
                    this.$refs.panel.innerHTML = html;
                } catch (e) {
                    if (token !== this.token) return;
                    this.$refs.panel.innerHTML = '<p class="py-10 text-error">Could not load this game\'s stats. Click the cover to try again.</p>';
                }
                this.loading = false;
            },
            // Session pagination inside the panel reloads the panel instead of leaving the page.
            followPanelLink(e) {
                const a = e.target.closest('a[data-panel-link]');
                if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
                e.preventDefault();
                this.load(a.href);
            },
        }));
    });
</script>
@endpush

