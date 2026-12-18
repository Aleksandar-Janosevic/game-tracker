@extends('layouts.app', ['title' => 'Game library'])

@section('content')
    <x-header title="Game library" subtitle="Pick a game to see its playtime." separator>
        <x-slot:actions>
            <x-button label="Export recap card" icon="o-share" class="btn-primary"
                      onclick="window.dispatchEvent(new CustomEvent('recap-open', { detail: 'recap-dashboard' }))" />
        </x-slot:actions>
    </x-header>

    @if (count($library))
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6">
            @foreach ($library as $item)
                @php $g = $item['game']; @endphp
                <a href="{{ route('games.show', $g['slug']) }}" class="group block min-w-0">
                    <x-card class="h-full overflow-hidden border border-base-300 bg-base-200 transition-colors group-hover:border-primary">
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
