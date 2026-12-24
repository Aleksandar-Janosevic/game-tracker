@props(['series', 'axis', 'barClass' => 'bg-emerald-500'])
{{-- Static monthly playtime chart (Jan to Dec). $series is recap.distribution_series, $axis is recap.playtime_axis. --}}
@php
    $max = end($axis)['seconds'];
@endphp
<div {{ $attributes->class(['flex gap-2']) }}>
    <div class="relative h-56 w-14 shrink-0">
        @foreach ($axis as $t)
            <span class="absolute right-0 translate-y-1/2 text-xs tabular-nums text-zinc-300" style="bottom: {{ $t['seconds'] / $max * 100 }}%">{{ $t['label'] }}</span>
        @endforeach
    </div>
    <div class="min-w-0 flex-1">
        <div class="relative h-56 border-b border-l border-zinc-600">
            @foreach ($axis as $t)
                @if ($t['seconds'] > 0)<div class="absolute inset-x-0 border-t border-zinc-600/70" style="bottom: {{ $t['seconds'] / $max * 100 }}%"></div>@endif
            @endforeach
            <div class="absolute inset-0 flex items-end gap-2 px-2">
                @foreach ($series as $b)
                    <div class="flex h-full min-w-0 flex-1 items-end" title="{{ $b['label'] }}: {{ \App\Services\StatsCompilerService::formatDuration($b['seconds']) }}">
                        <div class="w-full rounded-t-sm {{ $barClass }}" style="height: {{ $b['seconds'] > 0 ? max(1, $b['seconds'] / $max * 100) : 0 }}%"></div>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="mt-2 flex gap-2 px-2">
            @foreach ($series as $b)
                <span class="min-w-0 flex-1 text-center text-xs tabular-nums text-zinc-400"><span class="hidden sm:inline">{{ $b['label'] }}</span><span class="sm:hidden">{{ mb_substr($b['label'], 0, 1) }}</span></span>
            @endforeach
        </div>
    </div>
</div>
