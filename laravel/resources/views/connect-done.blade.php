@extends('layouts.app', ['title' => 'PC connected'])

@section('content')
    <div class="mx-auto mt-8 w-full max-w-sm space-y-6 text-center sm:mt-16">
        <div class="space-y-2">
            <x-icon name="o-check-circle" class="mx-auto size-10 text-primary" />
            <h1 class="text-2xl font-bold tracking-tight">This PC is connected</h1>
            <p class="text-base-content/60">You can close this tab and go back to Game Tracker.</p>
        </div>
        <x-button label="Go to my library" class="btn-ghost" :link="route('dashboard')" no-wire-navigate />
    </div>
@endsection
