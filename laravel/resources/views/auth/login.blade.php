@extends('layouts.app', ['title' => 'Log in'])

@section('content')
    <div class="mx-auto mt-8 w-full max-w-sm space-y-6 sm:mt-16">
        <div class="space-y-2 text-center">
            <i data-lucide="gamepad-2" stroke-width="1.5" class="mx-auto size-8 text-emerald-500"></i>
            <h1 class="text-xl font-semibold tracking-tight text-zinc-50">Log in</h1>
            <p class="text-sm text-zinc-500">Private playtime, just for you.</p>
        </div>

        <x-ui.card>
            <form method="POST" action="{{ route('login') }}" class="space-y-4">
                @csrf
                <div>
                    <x-ui.label for="email">Email</x-ui.label>
                    <x-ui.input type="email" name="email" :value="old('email')" required autofocus autocomplete="email" />
                </div>
                <div>
                    <x-ui.label for="password">Password</x-ui.label>
                    <x-ui.input type="password" name="password" required autocomplete="current-password" />
                </div>
                <label class="flex items-center gap-2 text-sm text-zinc-400">
                    <input type="checkbox" name="remember" value="1" class="size-4 rounded border-zinc-700 bg-zinc-950 accent-emerald-500">
                    Remember me
                </label>
                <x-ui.button variant="primary" class="w-full">Log in</x-ui.button>
            </form>
        </x-ui.card>

        <p class="text-center text-sm text-zinc-500">
            Have an invite code? <a href="{{ route('register') }}" class="text-zinc-100 underline underline-offset-4 hover:text-emerald-500">Register</a>
        </p>
    </div>
@endsection
