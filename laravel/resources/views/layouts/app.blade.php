<!DOCTYPE html>
<html lang="en" class="bg-zinc-950">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title.' · ' : '' }}{{ config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600|jetbrains-mono:400,500" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style type="text/tailwindcss">
        @theme {
            --font-sans: 'Inter', ui-sans-serif, system-ui, sans-serif;
            --font-mono: 'JetBrains Mono', ui-monospace, monospace;
        }
        [x-cloak] { display: none !important; }
    </style>

    <script defer src="https://cdn.jsdelivr.net/npm/@alpinejs/focus@3/dist/cdn.min.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3/dist/cdn.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/lucide@latest/dist/umd/lucide.min.js"></script>
    @stack('head')
</head>
<body class="min-h-screen bg-zinc-950 font-sans text-sm text-zinc-300 antialiased">

@auth
    <header class="border-b border-zinc-800 bg-zinc-950">
        <div class="mx-auto flex h-16 max-w-7xl items-center gap-4 px-4 sm:px-6">
            <a href="{{ route('dashboard') }}" class="flex shrink-0 items-center gap-2 font-semibold tracking-tight text-zinc-50">
                <i data-lucide="gamepad-2" stroke-width="1.5" class="size-5 text-emerald-500"></i>
                <span class="hidden sm:inline">{{ config('app.name') }}</span>
            </a>
            <nav class="flex items-center gap-1">
                <a href="{{ route('dashboard') }}"
                   @class(['rounded-md px-3 py-2 text-sm', 'bg-zinc-900 text-zinc-50' => request()->routeIs('dashboard'), 'text-zinc-400 hover:text-zinc-100' => ! request()->routeIs('dashboard')])>Dashboard</a>
            </nav>

            <div class="ml-auto flex min-w-0 items-center gap-2">
                <x-ui.button variant="secondary" size="sm" type="button" :spinner="false" x-on:click="$dispatch('open-modal', 'tracker-setup')">
                    <i data-lucide="download" stroke-width="1.5" class="size-4"></i>
                    <span class="hidden sm:inline">Tracker Setup</span>
                </x-ui.button>

                <div class="relative min-w-0" x-data="{ menu: false }" x-on:click.outside="menu = false" x-on:keydown.escape.window="menu = false">
                    <button type="button" x-on:click="menu = !menu" class="flex h-8 max-w-48 items-center gap-2 rounded-md border border-zinc-800 px-3 text-xs text-zinc-300 hover:bg-zinc-900">
                        <i data-lucide="user" stroke-width="1.5" class="size-4 shrink-0"></i>
                        <span class="truncate">{{ auth()->user()->email }}</span>
                    </button>
                    <div x-show="menu" x-cloak class="absolute right-0 z-40 mt-2 w-56 rounded-md border border-zinc-800 bg-zinc-900 p-2">
                        <p class="truncate px-3 py-2 text-xs text-zinc-500">{{ auth()->user()->name }}</p>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-zinc-300 hover:bg-zinc-800">
                                <i data-lucide="log-out" stroke-width="1.5" class="size-4"></i> Log out
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </header>
@endauth

<main class="mx-auto max-w-7xl px-4 py-8 sm:px-6">
    @if (session('status'))
        <div class="mb-6 flex items-center gap-2 rounded-lg border border-emerald-500/40 bg-zinc-900 px-4 py-3 text-sm text-emerald-500">
            <i data-lucide="check" stroke-width="1.5" class="size-4 shrink-0"></i>
            <span class="min-w-0">{{ session('status') }}</span>
        </div>
    @endif

    @yield('content')
</main>

@auth
    @include('partials.tracker-setup')
@endauth

<script>
    window.lucide && lucide.createIcons();
    document.addEventListener('alpine:initialized', () => window.lucide && lucide.createIcons());
</script>
@stack('scripts')
</body>
</html>
