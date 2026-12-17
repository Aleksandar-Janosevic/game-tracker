@props(['icon' => 'inbox', 'title', 'description' => null])
<div {{ $attributes->class(['flex flex-col items-center justify-center gap-4 rounded-lg border border-dashed border-zinc-800 p-8 text-center']) }}>
    <i data-lucide="{{ $icon }}" stroke-width="1.5" class="size-8 text-zinc-600"></i>
    <div class="min-w-0">
        <p class="text-sm font-medium tracking-tight text-zinc-100">{{ $title }}</p>
        @if ($description)<p class="mt-1 text-sm text-zinc-500">{{ $description }}</p>@endif
    </div>
    @isset($action){{ $action }}@endisset
</div>
