@props(['series', 'barClass' => 'bg-emerald-500'])
{{-- Static monthly share chart (Jan to Dec) with a % axis and gridlines. $series is recap.distribution_series. --}}
@php
    $max = collect($series)->max('percent') ?? 0;
    $niceMax = max(20, (int) (ceil($max / 20) * 20));
    $ticks = collect(range(0, 4))->map(fn ($i) => $niceMax * $i / 4);
@endphp
<div {{ $attributes->class(['flex gap-2']) }}>
    <div class="relative h-56 w-10 shrink-0">
        @foreach ($ticks as $t)
            <span class="absolute right-0 -translate-y-1/2 text-xs tabular-nums text-zinc-300" style="bottom: {{ $t / $niceMax * 100 }}%">{{ rtrim(rtrim(number_format($t, 1), '0'), '.') }}%</span>
        @endforeach
    </div>
    <div class="min-w-0 flex-1">
        <div class="relative h-56 border-b border-l border-zinc-600">
            @foreach ($ticks as $t)
                @if ($t > 0)<div class="absolute inset-x-0 border-t border-zinc-600/70" style="bottom: {{ $t / $niceMax * 100 }}%"></div>@endif
            @endforeach
            <div class="absolute inset-0 flex items-end gap-2 px-2">
                @foreach ($series as $b)
                    <div class="flex h-full min-w-0 flex-1 items-end" title="{{ $b['label'] }}: {{ number_format($b['percent'], 1) }}%">
                        <div class="w-full rounded-t-sm {{ $barClass }}" style="height: {{ $b['percent'] > 0 ? max(1, $b['percent'] / $niceMax * 100) : 0 }}%"></div>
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
