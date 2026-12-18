@extends('layouts.app', ['title' => 'Register'])

@section('content')
    <div class="mx-auto mt-8 w-full max-w-sm space-y-6 sm:mt-16">
        <div class="space-y-2 text-center">
            <x-icon name="o-puzzle-piece" class="mx-auto size-10 text-primary" />
            <h1 class="text-2xl font-bold tracking-tight">Create account</h1>
            <p class="text-base-content/60">You need an invite code to join.</p>
        </div>

        <x-card class="border border-base-300 bg-base-200">
            <form method="POST" action="{{ route('register') }}" class="space-y-3">
                @csrf
                <x-input label="Name" name="name" error-field="name" :value="old('name')" icon="o-user" required autofocus autocomplete="name" />
                <x-input label="Email" name="email" error-field="email" type="email" :value="old('email')" icon="o-envelope" required autocomplete="email" />
                <x-password label="Password" name="password" error-field="password" required autocomplete="new-password" right />
                <x-password label="Confirm password" name="password_confirmation" error-field="password_confirmation" required autocomplete="new-password" right />
                <x-input label="Invite code" name="invite_code" error-field="invite_code" :value="old('invite_code')" icon="o-key" class="font-mono" required autocomplete="off" />
                <input type="hidden" name="timezone" id="timezone" value="{{ old('timezone') }}">
                <x-button type="submit" label="Create account" class="btn-primary w-full" />
            </form>
        </x-card>

        <p class="text-center text-base-content/60">
            Already registered? <a href="{{ route('login') }}" class="link link-hover text-primary">Log in</a>
        </p>
    </div>
    <script>document.getElementById('timezone').value = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';</script>
@endsection
