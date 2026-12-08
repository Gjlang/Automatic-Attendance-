<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Laravel') }}</title>
        <link rel="manifest" href="/manifest.webmanifest">
        <meta name="theme-color" content="#4f46e5">
        <link rel="apple-touch-icon" href="/icons/icon-192.png">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased">
        <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-50 btn-primary">Skip to content</a>
        <div class="min-h-screen bg-gray-50">
            @include('layouts.navigation')

            <!-- Page Heading (with the shared Back button on every page except the dashboard) -->
            @php($showBack = ! request()->routeIs('dashboard'))
            @if (isset($header) || $showBack)
                <header class="bg-white border-b border-gray-200">
                    <div class="max-w-7xl mx-auto py-3 sm:py-5 px-4 sm:px-6 lg:px-8 space-y-1">
                        @if ($showBack)
                            <x-back-button />
                        @endif
                        {{ $header ?? '' }}
                    </div>
                </header>
            @endif

            <!-- Page Content -->
            <main id="main" tabindex="-1" class="focus:outline-none">
                {{ $slot }}
            </main>
        </div>
        <script>
            if ('serviceWorker' in navigator) {
                window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js'));
            }
        </script>
    </body>
</html>
