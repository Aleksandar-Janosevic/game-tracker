@extends('layouts.app', ['title' => 'Connect this PC'])

@section('content')
    <div class="mx-auto mt-8 w-full max-w-sm space-y-6 sm:mt-16">
        <div class="space-y-2 text-center">
            <x-icon name="o-computer-desktop" class="mx-auto size-10 text-primary" />
            <h1 class="text-2xl font-bold tracking-tight">Connect this PC</h1>
            <p class="text-base-content/60">Game Tracker will save the playtime from this PC to your account.</p>
        </div>

        <x-card class="border border-base-300 bg-base-200">
            <dl class="mb-5 space-y-3">
                <div class="flex justify-between gap-4">
                    <dt class="text-base-content/60">PC</dt>
                    <dd class="truncate font-medium">{{ $connect['name'] }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-base-content/60">Account</dt>
                    <dd class="truncate font-medium">{{ auth()->user()->email }}</dd>
                </div>
            </dl>

            {{-- One click only: the tracker stops listening after the first answer. --}}
            <form method="POST" action="{{ route('connect.approve') }}" class="space-y-2" onsubmit="this.querySelector('[type=submit]').disabled = true">
                @csrf
                @foreach ($connect as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
                <x-button type="submit" label="Connect this PC" class="btn-primary w-full" />
                <a href="{{ $cancelUrl }}" class="btn btn-ghost w-full">Cancel</a>
            </form>
        </x-card>

        <p class="text-center text-xs text-base-content/60">Only continue if you opened this page from Game Tracker.</p>
    </div>
@endsection
