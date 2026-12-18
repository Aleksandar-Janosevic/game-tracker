<!DOCTYPE html>
<html lang="en" data-theme="tracker">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title.' · ' : '' }}{{ config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|jetbrains-mono:400,500" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    @stack('head')
</head>
<body class="min-h-screen bg-base-100 font-sans text-sm antialiased">

@auth
    <x-nav sticky full-width class="border-b border-base-300 bg-base-100/95 backdrop-blur">
        <x-slot:brand>
            <a href="{{ route('dashboard') }}" class="flex items-center gap-2 font-semibold tracking-tight">
                <x-icon name="o-puzzle-piece" class="size-6 text-primary" />
                <span class="hidden sm:inline">{{ config('app.name') }}</span>
            </a>
        </x-slot:brand>

        <x-slot:actions>
            <x-button label="Tracker setup" icon="o-arrow-down-tray" class="btn-sm btn-ghost" responsive
                      onclick="document.getElementById('tracker-setup').showModal()" />

            <x-dropdown right>
                <x-slot:trigger>
                    <x-button icon="o-user-circle" class="btn-sm btn-ghost max-w-56" :label="auth()->user()->name" responsive />
                </x-slot:trigger>
                <x-menu-title :title="auth()->user()->email" />
                <x-menu-item title="Log out" icon="o-arrow-right-start-on-rectangle" class="cursor-pointer"
                             onclick="document.getElementById('logout-form').submit()" />
            </x-dropdown>
            <form id="logout-form" method="POST" action="{{ route('logout') }}" class="hidden">@csrf</form>
        </x-slot:actions>
    </x-nav>
@endauth

<x-main full-width>
    <x-slot:content>
        <div class="mx-auto max-w-7xl">
            @if (session('status'))
                <x-alert icon="o-check-circle" class="alert-success alert-soft mb-6" :title="session('status')" dismissible />
            @endif

            @yield('content')
        </div>
    </x-slot:content>
</x-main>

@auth
    @include('partials.tracker-setup')
@endauth

@livewireScripts
@stack('scripts')
</body>
</html>
