{{-- The business that runs Dukaandar comes from config/legal.php (.env); a missing value shows as "(not set)" --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Dukaandar</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css'])
</head>
<body class="font-sans antialiased bg-gradient-to-br from-primary-50 via-white to-primary-100 text-gray-700">
    <div class="mx-auto max-w-3xl px-4 py-10 sm:py-14">
        <header class="mb-8 flex items-center justify-between gap-4">
            <a href="{{ url('/') }}" class="text-xl font-bold tracking-tight text-brand-gradient">Dukaandar</a>
            <nav class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                <a href="{{ route('legal.privacy') }}" class="hover:text-primary-700 {{ request()->routeIs('legal.privacy') ? 'font-semibold text-primary-700' : 'text-gray-500' }}">Privacy Policy</a>
                <a href="{{ route('legal.terms') }}" class="hover:text-primary-700 {{ request()->routeIs('legal.terms') ? 'font-semibold text-primary-700' : 'text-gray-500' }}">Terms of Service</a>
                <a href="{{ route('legal.data-deletion') }}" class="hover:text-primary-700 {{ request()->routeIs('legal.data-deletion') ? 'font-semibold text-primary-700' : 'text-gray-500' }}">Data Deletion</a>
            </nav>
        </header>

        <main class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm sm:p-10">
            <h1 class="text-2xl font-bold text-gray-900">@yield('title')</h1>
            <p class="mt-1 text-sm text-gray-500">Last updated: {{ config('legal.updated') }}</p>

            <div class="mt-8 space-y-8 text-sm leading-relaxed [&_h2]:mb-2 [&_h2]:text-base [&_h2]:font-semibold [&_h2]:text-gray-900 [&_ul]:list-disc [&_ul]:space-y-1 [&_ul]:pl-5 [&_ol]:list-decimal [&_ol]:space-y-1 [&_ol]:pl-5 [&_p+p]:mt-2 [&_p+ul]:mt-2 [&_ul+p]:mt-2 [&_a]:text-primary-700 [&_a]:underline">
                @yield('content')
            </div>
        </main>

        <footer class="mt-8 text-center text-xs text-gray-500">
            <p>Dukaandar is operated by {{ config('legal.business_name') ?: '(not set)' }}, {{ config('legal.address') ?: '(not set)' }}.</p>
            <p class="mt-1">Contact: <a href="mailto:{{ config('legal.email') }}" class="underline">{{ config('legal.email') ?: '(not set)' }}</a></p>
        </footer>
    </div>
</body>
</html>
