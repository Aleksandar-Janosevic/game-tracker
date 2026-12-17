@props(['variant' => 'secondary', 'size' => 'md', 'type' => 'submit', 'href' => null, 'spinner' => true])
@php
    $variants = [
        'primary' => 'bg-emerald-500 text-zinc-950 hover:bg-emerald-400 border border-emerald-500',
        'secondary' => 'bg-zinc-900 text-zinc-100 hover:bg-zinc-800 border border-zinc-800',
        'ghost' => 'bg-transparent text-zinc-400 hover:text-zinc-100 hover:bg-zinc-800 border border-transparent',
        'danger' => 'bg-transparent text-red-500 hover:bg-red-500/10 border border-red-500/40',
    ];
    $sizes = ['sm' => 'h-8 px-3 text-xs gap-1', 'md' => 'h-10 px-4 text-sm gap-2'];
    $classes = 'inline-flex items-center justify-center rounded-md font-medium tracking-tight transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 focus-visible:ring-offset-2 focus-visible:ring-offset-zinc-950 disabled:opacity-50 disabled:cursor-not-allowed '
        .($variants[$variant] ?? $variants['secondary']).' '.($sizes[$size] ?? $sizes['md']);
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class([$classes]) }}>{{ $slot }}</a>
@else
    {{-- Alpine: x-data on the button itself; submitting its form shows the spinner and disables it. --}}
    <button type="{{ $type }}"
            x-data="{ busy: false }"
            @if ($type === 'submit' && $spinner)
                x-init="$el.form && $el.form.addEventListener('submit', () => { busy = true; setTimeout(() => busy = false, 8000) })"
            @endif
            :disabled="busy"
            {{ $attributes->class([$classes]) }}>
        <i data-lucide="loader-2" stroke-width="1.5" class="hidden size-4 animate-spin" :class="busy && '!block'"></i>
        {{ $slot }}
    </button>
@endif
