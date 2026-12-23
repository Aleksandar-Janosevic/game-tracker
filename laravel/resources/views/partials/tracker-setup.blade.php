{{-- Tracker Setup modal. Data comes from the layouts.app view composer ($trackerDownloadUrl, $apiTokens, $plainTextToken). --}}
<x-modal id="tracker-setup" title="Tracker setup" separator box-class="max-w-xl">
    <div x-data="{ copied: false, async copy(el) { try { await navigator.clipboard.writeText(el.value); } catch (e) { el.select(); document.execCommand('copy'); } this.copied = true; setTimeout(() => this.copied = false, 2000) } }"
         @if ($plainTextToken) x-init="$nextTick(() => document.getElementById('tracker-setup').showModal())" @endif
         class="space-y-6">

        <section class="space-y-3">
            <h3 class="font-semibold">Step 1: Download the tracker</h3>
            <p class="text-base-content/60">A single portable Windows app that lives in your tray and records finished sessions.</p>
            @if ($trackerDownloadUrl)
                <x-button label="Download Windows tracker (.exe)" icon="o-arrow-down-tray" class="btn-primary" :link="$trackerDownloadUrl" external no-wire-navigate />
            @else
                <x-badge value="Download link not configured" class="badge-warning badge-soft" />
            @endif
        </section>

        <section class="space-y-4 border-t border-base-300 pt-6">
            <h3 class="font-semibold">Step 2: Sign in from the tracker</h3>
            <p class="text-base-content/60">Open the tracker and click <strong>Sign in</strong>. Your browser opens here, you click <strong>Connect this PC</strong>, and that's it.</p>

            <details class="space-y-3" @if ($plainTextToken) open @endif>
                <summary class="cursor-pointer text-base-content/60 hover:text-base-content">Tracker asks for an API token?</summary>
                <p class="text-base-content/60">Older versions have no Sign in button. Generate a token and paste it into the tracker's Settings tab. It is shown only once.</p>

                @if ($plainTextToken)
                    <div class="flex items-end gap-2">
                        <x-input id="new-token" label="Your new token" class="font-mono" readonly :value="$plainTextToken" x-ref="token" x-on:focus="$el.select()" />
                        <x-button icon="o-clipboard-document" x-on:click="copy($refs.token)">
                            <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
                        </x-button>
                    </div>
                @endif

                <form method="POST" action="{{ route('tokens.store') }}" class="flex items-end gap-2">
                    @csrf
                    <div class="min-w-0 flex-1">
                        <x-input id="token-name" name="name" label="Token name" maxlength="64" placeholder="Gaming PC" />
                    </div>
                    <x-button type="submit" label="Generate" />
                </form>
            </details>

            <div class="space-y-2">
                <p class="text-xs font-medium text-base-content/60">Connected PCs</p>
                @forelse ($apiTokens as $token)
                    <div class="flex items-center justify-between gap-4 rounded-box border border-base-300 px-4 py-3">
                        <div class="min-w-0">
                            <p class="truncate font-medium">{{ $token['name'] }}</p>
                            <p class="truncate text-xs text-base-content/60">
                                Last used {{ $token['last_used_at'] ? \Illuminate\Support\Carbon::parse($token['last_used_at'])->timezone(auth()->user()->preferredTimezone())->diffForHumans() : 'never' }}
                            </p>
                        </div>
                        <form method="POST" action="{{ route('tokens.destroy', $token['id']) }}" class="shrink-0">
                            @csrf @method('DELETE')
                            <x-button type="submit" label="Disconnect" class="btn-error btn-soft btn-sm" />
                        </form>
                    </div>
                @empty
                    <p class="text-base-content/60">No PCs connected yet.</p>
                @endforelse
            </div>
        </section>
    </div>
</x-modal>
