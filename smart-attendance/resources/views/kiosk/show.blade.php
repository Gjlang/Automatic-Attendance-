{{-- R27 kiosk check-in page: full screen, camera always on. No inline script or style (CSP): the logic is
     resources/js/kiosk.js in the built app.js, which looks for [data-kiosk]. Nothing personal stays on screen. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Check in · {{ $kiosk->name }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-gray-950 text-white font-sans antialiased overflow-hidden select-none">
<main class="h-screen h-dvh w-screen flex flex-col" data-kiosk
      data-identify-url="{{ route('kiosk.identify') }}" data-confirm-url="{{ route('kiosk.confirm') }}">
    <header class="flex items-center justify-between px-6 py-3 text-gray-300 text-lg">
        <span>{{ config('app.name') }}</span>
        <span data-k-clock class="text-2xl font-semibold text-white tabular-nums"></span>
        <span>{{ $kiosk->name }}</span>
    </header>

    <section class="relative flex-1 flex items-center justify-center overflow-hidden">
        <video data-k-video class="h-full w-full object-cover -scale-x-100" autoplay muted playsinline></video>

        {{-- One overlay at a time (data-k-screen); kiosk.js shows it. --}}
        {{-- At the top: on tablets the browser bar can hide the bottom of the screen. --}}
        <div data-k-screen="ready" class="absolute top-6 inset-x-0 px-4 text-center">
            <p data-k-hint class="inline-block rounded-2xl bg-black/70 px-8 py-5 text-4xl font-bold shadow-lg">Look at the camera to check in or out</p>
        </div>

        <div data-k-screen="busy" class="hidden absolute inset-0 flex items-center justify-center bg-black/60">
            <p data-k-busy class="text-4xl font-semibold">Checking...</p>
        </div>

        <div data-k-screen="confirm" class="hidden absolute inset-0 flex items-center justify-center bg-black/80 p-6">
            <div class="max-w-2xl w-full text-center space-y-6">
                <p class="text-3xl text-gray-300">Is this you?</p>
                <p data-k-label class="text-5xl font-bold break-words"></p>
                <ul data-k-warnings class="space-y-2 text-xl text-amber-300"></ul>
                <p data-k-note class="text-2xl text-amber-200"></p>
                <div class="flex flex-wrap justify-center gap-4 pt-2">
                    <button type="button" data-k-yes class="rounded-2xl bg-green-600 px-10 py-6 text-3xl font-bold">Yes, check in</button>
                    <button type="button" data-k-no class="rounded-2xl bg-gray-600 px-10 py-6 text-3xl font-semibold">No, not me</button>
                </div>
            </div>
        </div>

        <div data-k-screen="result" class="hidden absolute inset-0 flex items-center justify-center p-6">
            <p data-k-result class="max-w-3xl rounded-3xl px-10 py-8 text-4xl font-bold text-center" role="status"></p>
        </div>

        <div data-k-screen="camera" class="hidden absolute inset-0 flex items-center justify-center bg-red-900 p-6 text-center">
            <div class="space-y-4">
                <p class="text-5xl font-bold">Camera needed, call HR</p>
                <p class="text-2xl text-red-100">The camera is blocked or missing on this device.</p>
            </div>
        </div>
    </section>
</main>
</body>
</html>
