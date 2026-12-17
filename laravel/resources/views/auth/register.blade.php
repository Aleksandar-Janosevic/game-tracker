@extends('layouts.app', ['title' => 'Register'])

@section('content')
    <div class="mx-auto mt-8 w-full max-w-sm space-y-6 sm:mt-16">
        <div class="space-y-2 text-center">
            <i data-lucide="gamepad-2" stroke-width="1.5" class="mx-auto size-8 text-emerald-500"></i>
            <h1 class="text-xl font-semibold tracking-tight text-zinc-50">Create account</h1>
            <p class="text-sm text-zinc-500">You need an invite code to join.</p>
        </div>

        <x-ui.card>
            <form method="POST" action="{{ route('register') }}" class="space-y-4">
                @csrf
                <div>
                    <x-ui.label for="name">Name</x-ui.label>
                    <x-ui.input name="name" :value="old('name')" required autofocus autocomplete="name" />
                </div>
                <div>
                    <x-ui.label for="email">Email</x-ui.label>
                    <x-ui.input type="email" name="email" :value="old('email')" required autocomplete="email" />
                </div>
                <div>
                    <x-ui.label for="password">Password</x-ui.label>
                    <x-ui.input type="password" name="password" required autocomplete="new-password" />
                </div>
                <div>
                    <x-ui.label for="password_confirmation">Confirm password</x-ui.label>
                    <x-ui.input type="password" name="password_confirmation" required autocomplete="new-password" />
                </div>
                <div>
                    <x-ui.label for="invite_code">Invite code</x-ui.label>
                    <x-ui.input name="invite_code" mono :value="old('invite_code')" required autocomplete="off" />
                </div>
                <input type="hidden" name="timezone" id="timezone" value="{{ old('timezone') }}">
                <x-ui.button variant="primary" class="w-full">Create account</x-ui.button>
            </form>
        </x-ui.card>

        <p class="text-center text-sm text-zinc-500">
            Already registered? <a href="{{ route('login') }}" class="text-zinc-100 underline underline-offset-4 hover:text-emerald-500">Log in</a>
        </p>
    </div>
    <script>document.getElementById('timezone').value = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';</script>
@endsection
