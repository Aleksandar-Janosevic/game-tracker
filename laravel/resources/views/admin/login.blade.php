@extends('admin.layout', ['title' => 'Admin login'])

@section('content')
    <main class="mx-auto w-full max-w-xs space-y-6 px-4 pt-24">
        <h1 class="text-center text-xl font-semibold">Admin</h1>

        <form method="POST" action="{{ route('admin.login') }}" class="space-y-3">
            @csrf
            <x-input label="Username" name="username" error-field="username" :value="old('username')" required autofocus autocomplete="username" />
            <x-input label="Password" name="password" error-field="password" type="password" required autocomplete="current-password" />
            <x-button type="submit" label="Log in" class="btn-primary w-full" />
        </form>
    </main>
@endsection
