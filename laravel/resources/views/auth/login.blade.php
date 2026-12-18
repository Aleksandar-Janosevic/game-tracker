@extends('layouts.app', ['title' => 'Log in'])

@section('content')
    <div class="mx-auto mt-8 w-full max-w-sm space-y-6 sm:mt-16">
        <div class="space-y-2 text-center">
            <x-icon name="o-puzzle-piece" class="mx-auto size-10 text-primary" />
            <h1 class="text-2xl font-bold tracking-tight">Log in</h1>
            <p class="text-base-content/60">Private playtime, just for you.</p>
        </div>

        <x-card class="border border-base-300 bg-base-200">
            <form method="POST" action="{{ route('login') }}" class="space-y-3">
                @csrf
                <x-input label="Email" name="email" error-field="email" type="email" :value="old('email')" icon="o-envelope" required autofocus autocomplete="email" />
                <x-password label="Password" name="password" error-field="password" required autocomplete="current-password" right />
                <x-checkbox label="Remember me" name="remember" value="1" class="checkbox-primary checkbox-sm" />
                <x-button type="submit" label="Log in" class="btn-primary w-full" />
            </form>
        </x-card>

        <p class="text-center text-base-content/60">
            Have an invite code? <a href="{{ route('register') }}" class="link link-hover text-primary">Register</a>
        </p>
    </div>
@endsection
