{{-- Tracker Setup modal. Data comes from the layouts.app view composer ($trackerDownloadUrl, $apiTokens, $plainTextToken). --}}
<x-ui.modal name="tracker-setup" title="Tracker Setup" max-width="max-w-xl">
    <div x-data="{ copied: false, async copy(el) { try { await navigator.clipboard.writeText(el.value); } catch (e) { el.select(); document.execCommand('copy'); } this.copied = true; setTimeout(() => this.copied = false, 2000) } }"
         @if ($plainTextToken) x-init="$nextTick(() => $dispatch('open-modal', 'tracker-setup'))" @endif
         class="space-y-6">

        <section class="space-y-3">
            <h3 class="text-sm font-semibold tracking-tight text-zinc-50">Step 1: Download the tracker</h3>
            <p class="text-sm text-zinc-500">A single portable Windows app that lives in your tray and records finished sessions.</p>
            @if ($trackerDownloadUrl)
                <x-ui.button variant="primary" :href="$trackerDownloadUrl">
                    <i data-lucide="download" stroke-width="1.5" class="size-4"></i> Download Windows Tracker (.exe)
                </x-ui.button>
            @else
                <x-ui.badge variant="warning">Download link not configured</x-ui.badge>
            @endif
        </section>

        <section class="space-y-4 border-t border-zinc-800 pt-6">
            <h3 class="text-sm font-semibold tracking-tight text-zinc-50">Step 2: Generate an API token</h3>
            <p class="text-sm text-zinc-500">Paste the token into the tracker's Settings tab. It is shown only once.</p>

            @if ($plainTextToken)
                <div class="space-y-2">
                    <x-ui.label for="new-token">Your new token</x-ui.label>
                    <div class="flex gap-2">
                        <x-ui.input id="new-token" mono readonly class="truncate" :value="$plainTextToken" x-ref="token" x-on:focus="$el.select()" />
                        <x-ui.button variant="secondary" type="button" :spinner="false" x-on:click="copy($refs.token)">
                            <i data-lucide="copy" stroke-width="1.5" class="size-4"></i>
                            <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                        </x-ui.button>
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('tokens.store') }}" class="flex items-end gap-2">
                @csrf
                <div class="min-w-0 flex-1">
                    <x-ui.label for="token-name">Token name</x-ui.label>
                    <x-ui.input id="token-name" name="name" maxlength="64" placeholder="Gaming PC" />
                </div>
                <x-ui.button variant="primary">Generate</x-ui.button>
            </form>

            <div class="space-y-2">
                <p class="text-xs font-medium text-zinc-400">Active tokens</p>
                @forelse ($apiTokens as $token)
                    <div class="flex items-center justify-between gap-4 rounded-md border border-zinc-800 px-4 py-3">
                        <div class="min-w-0">
                            <p class="truncate text-sm text-zinc-100">{{ $token['name'] }}</p>
                            <p class="truncate text-xs tabular-nums text-zinc-500">
                                Last used {{ $token['last_used_at'] ? \Illuminate\Support\Carbon::parse($token['last_used_at'])->timezone(auth()->user()->preferredTimezone())->diffForHumans() : 'never' }}
                            </p>
                        </div>
                        <form method="POST" action="{{ route('tokens.destroy', $token['id']) }}" class="shrink-0">
                            @csrf @method('DELETE')
                            <x-ui.button variant="danger" size="sm">Revoke</x-ui.button>
                        </form>
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">No active tokens yet.</p>
                @endforelse
            </div>
        </section>
    </div>
</x-ui.modal>
