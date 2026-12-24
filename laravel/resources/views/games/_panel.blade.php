@php
    use App\Services\StatsCompilerService as S;
    $delta = $kpis['week_delta_percent'];
@endphp
{{-- A game's stats. Rendered inside games.show, or alone as the fragment the library loads under its grid. --}}
    <div class="space-y-8">
        @if ($asPanel)
            <div class="flex items-center justify-between gap-4">
                <h2 class="text-xl font-bold tracking-tight">{{ $game['title'] }}</h2>
                <x-button icon="o-x-mark" class="btn-ghost btn-sm btn-circle" x-on:click="close()" aria-label="Close" />
            </div>
        @else
            <x-button label="Game library" icon="o-arrow-left" :link="route('dashboard', ['game' => $game['slug']])" class="btn-ghost btn-sm" no-wire-navigate />
        @endif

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
                            <div class="flex h-full items-center justify-center text-zinc-700"><x-icon name="o-photo" class="size-6" /></div>
                        @endif
                    </div>

                    <div class="min-w-0 flex-1 text-right">
                        <h1 class="truncate text-3xl font-bold tracking-tight text-zinc-50 sm:text-5xl">{{ $game['title'] }}</h1>

                        <dl class="mt-6 grid grid-cols-2 items-start justify-end gap-x-4 gap-y-4 tabular-nums sm:flex sm:flex-wrap sm:gap-x-8">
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
                            <div class="flex flex-col text-center">
                                <dt class="order-2 text-xs text-zinc-300">{{ $recap['first_played_label'] ?? 'No sessions yet' }}</dt>
                                <dd class="flex h-9 items-center justify-center sm:h-10"><x-icon name="o-clock" class="size-7! sm:size-8! text-zinc-50" /></dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4">
                    <p class="text-sm text-zinc-200">
                        {{ $recap['first_played_at'] ? 'You first played this game in '.$recap['first_played_at']->format('F Y').'.' : '' }}
                        <span class="text-zinc-400">Share of playtime by month, {{ $recap['period_label'] }}.</span>
                    </p>
                    <x-button label="Export recap card" icon="o-share" class="btn-primary"
                              onclick="window.dispatchEvent(new CustomEvent('recap-open', { detail: 'recap-game' }))" />
                </div>

                <x-monthly-chart :series="$recap['distribution_series']" />
            </div>
        </section>

        {{-- KPIs --}}
        <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <x-stat title="Total time played" :value="S::formatDuration($kpis['total_seconds'])" :description="number_format($kpis['total_hours'], 1).' hours'"
                    icon="o-clock" color="text-primary" class="border border-base-300 bg-base-200" />
            <x-stat title="This week" :value="S::formatDuration($kpis['this_week_seconds'])"
                    :description="$delta === null ? 'No data last week' : ($delta >= 0 ? '+' : '').number_format($delta, 1).'% vs last week'"
                    icon="{{ $delta !== null && $delta < 0 ? 'o-arrow-trending-down' : 'o-arrow-trending-up' }}"
                    color="{{ $delta !== null && $delta < 0 ? 'text-error' : 'text-primary' }}" class="border border-base-300 bg-base-200" />
            <x-stat title="Last session" :value="$kpis['last_session'] ? S::formatDuration($kpis['last_session']['duration_seconds']) : 'None'"
                    icon="o-play" color="text-primary" class="border border-base-300 bg-base-200" />
            <x-stat title="Last opened" :value="$kpis['last_opened_at']?->diffForHumans(short: true) ?? 'Never'" :description="$kpis['last_opened_at']?->format('M j, H:i')"
                    icon="o-calendar" color="text-primary" class="border border-base-300 bg-base-200" />
            <x-stat title="Total sessions" :value="number_format($kpis['total_sessions'])" :description="'Avg '.S::formatDuration($kpis['avg_session_seconds'])"
                    icon="o-queue-list" color="text-primary" class="border border-base-300 bg-base-200" />
        </section>

        {{-- Trend --}}
        <div x-data="gameTrend(@js(route('stats.series')), @js($game['id']), @js($series), @js($range))">
            <x-card title="Playtime" separator class="border border-base-300 bg-base-200">
                <x-slot:menu>
                    <div class="join">
                        @foreach (['7d' => '7D', '30d' => '30D', '1y' => '1Y'] as $key => $label)
                            <button type="button" x-on:click="setRange('{{ $key }}')"
                                    :class="range === '{{ $key }}' ? 'btn-primary' : 'btn-ghost border-base-300'"
                                    class="btn btn-xs join-item tabular-nums">{{ $label }}</button>
                        @endforeach
                    </div>
                </x-slot:menu>
                <div class="h-96"><canvas x-ref="canvas" aria-label="Playtime trend"></canvas></div>
            </x-card>
        </div>

        {{-- Sessions table, with a dialog to correct or delete one --}}
        <div x-data="sessionEditor(@js(route('sessions.update', '__id__')), @js($asPanel), @js(route('dashboard')))">
        <x-card title="Sessions" :subtitle="number_format($sessions->total()).' recorded'" separator class="border border-base-300 bg-base-200">
            <div class="overflow-x-auto">
                <table class="table tabular-nums max-sm:[&_td]:px-1 max-sm:[&_th]:px-1">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th class="hidden sm:table-cell">Start → End</th>
                            <th class="text-right">Duration</th>
                            <th class="w-0"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sessions as $session)
                            @php
                                $start = $session->started_at->copy()->setTimezone($timezone);
                                $end = $session->ended_at->copy()->setTimezone($timezone);
                            @endphp
                            <tr class="hover:bg-base-300/50" data-id="{{ $session->id }}" data-date="{{ $start->format('D, M j Y') }}"
                                data-start="{{ $start->format('Y-m-d\TH:i') }}" data-end="{{ $end->format('Y-m-d\TH:i') }}"
                                data-duration="{{ S::formatDuration($session->duration_seconds) }}">
                                <td class="whitespace-nowrap">
                                    <span class="max-sm:hidden">{{ $start->format('D,') }}</span> {{ $start->format('M j Y') }}
                                    {{-- Phones: the times sit under the date, so the duration fits on screen --}}
                                    <div class="text-xs text-base-content/60 sm:hidden">{{ $start->format('H:i') }} → {{ $end->format('H:i') }}@if (! $start->isSameDay($end)) <x-badge value="+1d" class="badge-ghost badge-xs" />@endif</div>
                                </td>
                                <td class="hidden whitespace-nowrap text-base-content/60 sm:table-cell">{{ $start->format('H:i') }} → {{ $end->format('H:i') }}@if (! $start->isSameDay($end)) <x-badge value="+1d" class="badge-ghost badge-xs" />@endif</td>
                                <td class="whitespace-nowrap text-right">{{ S::formatDuration($session->duration_seconds) }}</td>
                                <td class="whitespace-nowrap py-0 pl-0 text-right">
                                    <x-button icon="o-pencil" class="btn-ghost btn-sm btn-square" x-on:click="open($el.closest('tr'), false)" aria-label="Edit session" title="Edit session" />
                                    <x-button icon="o-trash" class="btn-ghost btn-sm btn-square hover:text-error" x-on:click="open($el.closest('tr'), true)" aria-label="Delete session" title="Delete session" />
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-8 text-center text-base-content/60">No sessions recorded.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($sessions->hasPages())
                <div class="mt-4 flex items-center justify-between gap-4 text-xs tabular-nums text-base-content/60">
                    <span>Page {{ $sessions->currentPage() }} of {{ $sessions->lastPage() }}</span>
                    <div class="join">
                        <x-button label="Previous" icon="o-chevron-left" class="btn-sm join-item" :link="$sessions->previousPageUrl()" :disabled="$sessions->onFirstPage()" no-wire-navigate :data-panel-link="$asPanel" />
                        <x-button label="Next" icon-right="o-chevron-right" class="btn-sm join-item" :link="$sessions->nextPageUrl()" :disabled="! $sessions->hasMorePages()" no-wire-navigate :data-panel-link="$asPanel" />
                    </div>
                </div>
            @endif
        </x-card>

        <x-modal id="session-editor" x-ref="dialog" box-class="max-w-md" without-trap-focus aria-labelledby="session-editor-title">
            <h3 id="session-editor-title" class="text-xl font-bold tracking-tight" x-text="deleting ? 'Delete session' : 'Edit session'"></h3>
            <form class="mt-5 space-y-3" x-on:submit.prevent="submit()" x-on:input="error = ''">
                <p x-show="deleting">
                    Delete the session from <span class="font-medium" x-text="session.date"></span> (<span x-text="session.duration"></span>)? It can't be undone.
                </p>
                <div x-show="!deleting" class="space-y-3">
                    <x-input label="Start" type="datetime-local" x-model="start" x-bind:required="!deleting" />
                    <x-input label="End" type="datetime-local" x-model="end" x-bind:required="!deleting" />
                    <p class="text-base-content/60">Playtime: <span class="font-medium tabular-nums text-base-content" x-text="playtime()"></span></p>
                </div>
                <p x-show="error" x-text="error" class="text-error" role="alert"></p>
                <div class="flex justify-end gap-2 pt-2">
                    <x-button label="Cancel" class="btn-ghost" x-on:click="$refs.dialog.close()" />
                    <x-button type="submit" x-show="!deleting" label="Save" class="btn-primary" x-bind:disabled="busy" />
                    <x-button type="submit" x-show="deleting" label="Delete session" class="btn-error" x-bind:disabled="busy" />
                </div>
            </form>
        </x-modal>
        </div>
    </div>

    <x-recap-modal name="recap-game" :url="route('games.recap', $game['slug'])" initial="year" :filename="$game['slug'].'-recap'" />
