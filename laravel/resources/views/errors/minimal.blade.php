{{--
    Every error page: Laravel's own 401, 403, 404, 419, 429, 500 and 503 views extend "errors::minimal".
    Standalone on purpose, without the app layout: it must also render when the database is down or there is no session.
--}}
<!DOCTYPE html>
<html lang="en" data-theme="tracker">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ config('app.name') }}</title>
    @include('partials.favicons')
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700" rel="stylesheet">
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-[radial-gradient(ellipse_80%_50%_at_50%_-10%,rgba(16,185,129,0.16),transparent_70%)] font-sans text-sm antialiased">
    <main class="flex min-h-screen flex-col items-center justify-center gap-6 px-6 text-center">
        <x-icon name="o-puzzle-piece" class="size-10 text-primary" />
        <div class="space-y-2">
            <p class="text-5xl font-bold tracking-tight tabular-nums">@yield('code')</p>
            <h1 class="text-base text-base-content/60">@yield('message')</h1>
        </div>
        <a href="{{ url('/') }}" class="btn btn-primary">Go to my library</a>
    </main>
</body>
</html>
