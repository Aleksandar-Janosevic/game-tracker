@extends('layouts.app', ['title' => 'Game library'])

@section('content')
    @include('partials.chart-setup')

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
        <div x-data="libraryPanel(@js(request('game')))" x-on:click="followPanelLink($event)">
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
                       x-on:click.prevent="toggle(@js($g['slug']), @js(route('games.panel', $g['slug'])), @js($g['hero_url'] ?? $g['cover_url']))"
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
                <div x-show="loading" class="flex items-center gap-2 py-10 text-base-content/60"><span class="loading loading-spinner loading-sm"></span> Loading stats...</div>
                <div x-ref="panel" x-show="!loading"></div>
            </div>
        </div>
    @else
        <div class="flex flex-col items-center gap-4 rounded-box border border-dashed border-base-300 px-6 py-16 text-center">
            <x-icon name="o-rectangle-stack" class="size-10 text-base-content/30" />
            <div>
                <p class="text-base font-semibold">Your library is empty</p>
                <p class="mt-1 text-base-content/60">Download the tracker, paste in an API token, and your games will show up here after their first session.</p>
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
        Alpine.data('libraryPanel', (initialSlug) => ({
            slug: null, url: null, backdrop: null, loading: false,
            init() {
                if (initialSlug) {
                    const card = [...this.$el.querySelectorAll('a[data-slug]')].find(a => a.dataset.slug === initialSlug);
                    card && this.$nextTick(() => card.click());
                }
            },
            toggle(slug, url, art) {
                if (this.slug === slug) return this.close();
                this.slug = slug; this.backdrop = art || null;
                this.load(url, true);
            },
            close() {
                this.slug = null; this.backdrop = null; this.$refs.panel.innerHTML = '';
                history.replaceState(null, '', location.pathname);
            },
            async load(url, scroll = false) {
                this.loading = true;
                try {
                    const res = await fetch(url, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                    if (!res.ok) throw new Error(res.status);
                    this.$refs.panel.innerHTML = await res.text();
                    history.replaceState(null, '', '?game=' + encodeURIComponent(this.slug));
                } catch (e) {
                    this.$refs.panel.innerHTML = '<p class="py-10 text-error">Could not load this game\'s stats.</p>';
                }
                this.loading = false;
                if (scroll) this.$nextTick(() => this.$refs.panelBox.scrollIntoView({ behavior: 'smooth', block: 'start' }));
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

