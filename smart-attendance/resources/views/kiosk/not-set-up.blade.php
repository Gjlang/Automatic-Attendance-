{{-- R27: shown for any /kiosk request without a working kiosk cookie (unknown, revoked, wrong network). --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Not set up · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen flex items-center justify-center bg-gray-900 text-white font-sans p-6">
    <main class="text-center space-y-4" data-testid="kiosk-not-set-up">
        <h1 class="text-3xl font-bold">This device is not set up</h1>
        <p class="text-lg text-gray-300">It is not a check-in kiosk. Please ask HR.</p>
    </main>
</body>
</html>
