@extends('admin.layout', ['title' => 'Users'])

@section('content')
    <main class="mx-auto w-full max-w-5xl space-y-6 px-4 py-8">
        <header class="flex items-center justify-between">
            <h1 class="text-xl font-semibold">Users</h1>
            <form method="POST" action="{{ route('admin.logout') }}">
                @csrf
                <button class="btn btn-ghost btn-sm">Log out</button>
            </form>
        </header>

        @if (session('status'))
            <p role="status" class="rounded-box border border-base-300 bg-base-200 px-4 py-3">{{ session('status') }}</p>
        @endif

        @if ($reset = session('new_password'))
            <div role="status" class="rounded-box border border-primary/40 bg-base-200 px-4 py-3">
                <p>New password for <strong>{{ $reset['name'] }}</strong>. Copy it now, it is shown only once.</p>
                <p class="mt-2 select-all font-mono text-base text-primary" data-new-password>{{ $reset['password'] }}</p>
            </div>
        @endif

        <div class="overflow-x-auto rounded-box border border-base-300">
            <table class="table">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Email</th>
                        <th>IP</th>
                        <th>Last login</th>
                        <th><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($users as $user)
                        <tr>
                            <td class="max-w-48 truncate font-medium" title="{{ $user->name }}">{{ $user->name }}</td>
                            <td>{{ $user->email }}</td>
                            <td class="font-mono text-xs">{{ $user->last_login_ip ?? '-' }}</td>
                            <td class="whitespace-nowrap">
                                @if ($user->last_login_at)
                                    <time datetime="{{ $user->last_login_at->toIso8601ZuluString() }}">{{ $user->last_login_at->format('Y-m-d H:i') }} UTC</time>
                                @else
                                    -
                                @endif
                            </td>
                            <td>
                                <div class="flex justify-end gap-2">
                                    <form method="POST" action="{{ route('admin.users.reset-password', $user) }}"
                                          data-confirm="Reset the password for {{ $user->name }} ({{ $user->email }})? They will be signed out.">
                                        @csrf
                                        <button class="btn btn-ghost btn-sm whitespace-nowrap">Reset password</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.users.destroy', $user) }}"
                                          data-confirm="Delete {{ $user->name }} ({{ $user->email }}) and all their play history? This cannot be undone.">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-ghost btn-sm text-error">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-base-content/60">No users yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $users->links() }}
    </main>

    <script>
        document.querySelectorAll('form[data-confirm]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (! confirm(form.dataset.confirm)) event.preventDefault();
            });
        });
        // Show times in the admin's own timezone.
        document.querySelectorAll('time').forEach((el) => {
            el.textContent = new Date(el.dateTime).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
        });
    </script>
@endsection
