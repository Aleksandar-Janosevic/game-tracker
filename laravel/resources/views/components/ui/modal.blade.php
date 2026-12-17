@props(['name', 'title' => null, 'maxWidth' => 'max-w-lg'])
{{-- Open with: $dispatch('open-modal', 'name') ; close with Escape, backdrop click or the X button. --}}
<div x-data="{ open: false }"
     x-on:open-modal.window="if ($event.detail === '{{ $name }}') { open = true; $nextTick(() => window.lucide && lucide.createIcons()) }"
     x-on:close-modal.window="if (!$event.detail || $event.detail === '{{ $name }}') open = false"
     x-on:keydown.escape.window="open = false"
     x-show="open" x-cloak
     class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:p-8"
     role="dialog" aria-modal="true">
    <div class="fixed inset-0 bg-zinc-950/80" x-show="open" x-on:click="open = false"></div>
    <div x-show="open" x-trap.noscroll="open"
         class="relative z-10 my-auto w-full {{ $maxWidth }} rounded-lg border border-zinc-800 bg-zinc-900">
        <div class="flex items-center justify-between gap-4 border-b border-zinc-800 px-6 py-4">
            <h2 class="truncate text-base font-semibold tracking-tight text-zinc-50">{{ $title }}</h2>
            <button type="button" x-on:click="open = false" class="text-zinc-500 hover:text-zinc-100" aria-label="Close">
                <i data-lucide="x" stroke-width="1.5" class="size-5"></i>
            </button>
        </div>
        <div class="p-6">{{ $slot }}</div>
    </div>
</div>
