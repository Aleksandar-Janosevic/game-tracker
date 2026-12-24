@extends('layouts.app', ['title' => 'Account'])

@php
    $user = auth()->user();
    $selectedTimezone = old('timezone', $user->preferredTimezone());
@endphp

@section('content')
    <div class="mx-auto w-full max-w-xl space-y-6">
        <x-header title="Account" separator class="mb-6!" />

        <x-card title="Details" class="border border-base-300 bg-base-200">
            <form method="POST" action="{{ route('account.update') }}" class="space-y-3"
                  x-data="{ email: @js(old('email', $user->email)), saved: @js($user->email) }">
                @csrf @method('PUT')
                <x-input label="Name" name="name" error-field="name" :value="old('name', $user->name)" icon="o-user" required autocomplete="name" />
                @if ($user->isAdmin())
                    <x-input label="Email" name="email" error-field="email" type="email" :value="$user->email" icon="o-envelope" readonly
                             hint="This is the admin account, so its email can't be changed here." />
                @else
                    <x-input label="Email" name="email" error-field="email" type="email" :value="old('email', $user->email)" icon="o-envelope" required autocomplete="email" x-model="email" />
                    <div x-show="email.trim().toLowerCase() !== saved" x-cloak>
                        <x-password label="Your password, to change your email" name="email_password" error-field="email_password" autocomplete="current-password" right />
                    </div>
                @endif
                <fieldset class="fieldset py-0">
                    <legend class="fieldset-legend mb-0.5">Time zone</legend>
                    <select name="timezone" class="select w-full" aria-label="Time zone" required>
                        @foreach ($timezones as $tz)
                            <option value="{{ $tz }}" @selected($tz === $selectedTimezone)>{{ str_replace('_', ' ', $tz) }}</option>
                        @endforeach
                    </select>
                    @error('timezone') <div class="text-error">{{ $message }}</div> @enderror
                    <div class="fieldset-label">Used for the dates and times in your stats.</div>
                </fieldset>
                <x-button type="submit" label="Save details" class="btn-primary" />
            </form>
        </x-card>

        <x-card title="Password" class="border border-base-300 bg-base-200">
            <form method="POST" action="{{ route('account.password') }}" class="space-y-3">
                @csrf @method('PUT')
                <x-password label="Current password" name="current_password" error-field="current_password" required autocomplete="current-password" right />
                <x-password label="New password" name="password" error-field="password" required autocomplete="new-password" right />
                <x-password label="Confirm new password" name="password_confirmation" error-field="password_confirmation" required autocomplete="new-password" right />
                <p class="text-xs text-base-content/60">This logs you out in other browsers. Your connected PCs keep working.</p>
                <x-button type="submit" label="Change password" class="btn-primary" />
            </form>
        </x-card>

        @unless ($user->isAdmin())
            <x-card title="Delete account" class="border border-base-300 bg-base-200">
                <div x-data="{ open: @js($errors->has('delete_password')) }" class="space-y-3">
                    <p class="text-base-content/60">This permanently deletes your account and all your play history, and disconnects your PCs. It can't be undone.</p>
                    <x-button label="Delete account" class="btn-error btn-soft" x-show="!open" x-on:click="open = true" />
                    <form x-show="open" x-cloak method="POST" action="{{ route('account.destroy') }}" class="space-y-3">
                        @csrf @method('DELETE')
                        <x-password label="Your password, to confirm" name="delete_password" error-field="delete_password" required autocomplete="current-password" right />
                        <div class="flex gap-2">
                            <x-button type="submit" label="Delete my account" class="btn-error" />
                            <x-button label="Cancel" class="btn-ghost" x-on:click="open = false" />
                        </div>
                    </form>
                </div>
            </x-card>
        @endunless
    </div>
@endsection
