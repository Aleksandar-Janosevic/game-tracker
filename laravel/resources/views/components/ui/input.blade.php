@props(['name' => null, 'type' => 'text', 'mono' => false])
@php $hasError = $name && $errors->has($name); @endphp
<div class="min-w-0">
    <input type="{{ $type }}"
           @if ($name) name="{{ $name }}" id="{{ $attributes->get('id', $name) }}" @endif
           {{ $attributes->class([
                'block h-10 w-full rounded-md border bg-zinc-950 px-3 text-sm text-zinc-100 placeholder-zinc-600 transition-colors focus:outline-none focus:ring-2 disabled:opacity-50',
                'font-mono' => $mono,
                'border-zinc-800 focus:border-emerald-500 focus:ring-emerald-500/40' => ! $hasError,
                'border-red-500 focus:border-red-500 focus:ring-red-500/40' => $hasError,
           ]) }}>
    @if ($name)
        @error($name)
            <p class="mt-2 text-xs text-red-500">{{ $message }}</p>
        @enderror
    @endif
</div>
