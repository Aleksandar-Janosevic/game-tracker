@props(['padded' => true])
<div {{ $attributes->class(['rounded-lg border border-zinc-800 bg-zinc-900 min-w-0']) }}>
    @isset($header)
        <div class="flex items-center justify-between gap-4 border-b border-zinc-800 px-6 py-4">
            {{ $header }}
        </div>
    @endisset
    <div @class(['p-6' => $padded])>
        {{ $slot }}
    </div>
    @isset($footer)
        <div class="border-t border-zinc-800 px-6 py-4">
            {{ $footer }}
        </div>
    @endisset
</div>
