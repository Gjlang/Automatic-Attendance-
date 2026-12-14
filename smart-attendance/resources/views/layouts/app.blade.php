<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- Tab title = the page's heading (its h1/h2 only, not the buttons next to it). --}}
        @php($pageTitle = isset($header) && preg_match('/<h[12][^>]*>(.*?)<\/h[12]>/s', (string) $header, $m) ? trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1])))) : '')
        <title>{{ $pageTitle !== '' ? \Illuminate\Support\Str::limit($pageTitle, 60).' · ' : '' }}{{ config('app.name', 'Laravel') }}</title>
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
            {{-- Room for the phone bottom bar (layouts.navigation) so it never covers the last row. --}}
            <main id="main" tabindex="-1" class="focus:outline-none @can('use-attendance') pb-20 sm:pb-0 @endcan">
                {{ $slot }}
            </main>
        </div>
        <script nonce="{{ Vite::cspNonce() }}">
            if ('serviceWorker' in navigator) {
                window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js'));
            }
        </script>
            {{-- Shared "Are you sure?" box for data-confirm forms and buttons (resources/js/app.js). --}}
        <dialog id="confirm-dialog" class="rounded-2xl p-0 shadow-xl backdrop:bg-gray-900/50 w-[min(28rem,calc(100vw-2rem))]" aria-labelledby="confirm-title">
            <form method="dialog" class="p-5 space-y-4" data-no-busy>
                <h2 id="confirm-title" class="font-semibold text-gray-900">Please confirm</h2>
                <p data-confirm-text class="text-sm text-gray-700"></p>
                <div class="flex justify-end gap-2">
                    <button value="cancel" class="px-4 py-2 border rounded-lg text-sm" autofocus>Cancel</button>
                    <button value="ok" class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium">Yes, continue</button>
                </div>
            </form>
        </dialog>
    </body>
</html>
