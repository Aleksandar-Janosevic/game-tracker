@props(['variant' => 'neutral'])
@php
    $variants = [
        'neutral' => 'border-zinc-700 text-zinc-400',
        'success' => 'border-emerald-500/40 text-emerald-400',
        'warning' => 'border-amber-500/40 text-amber-500',
        'danger' => 'border-red-500/40 text-red-500',
    ];
@endphp
<span {{ $attributes->class(['inline-flex items-center gap-1 rounded border px-2 py-0.5 text-xs font-medium tabular-nums whitespace-nowrap', $variants[$variant] ?? $variants['neutral']]) }}>{{ $slot }}</span>
