{{-- No-login approve / reject page opened from the request email (EmailDecisionController). Opening it changes nothing. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Borrow request #{{ $req->id }} · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="font-sans antialiased bg-gray-50">
<main class="max-w-3xl mx-auto px-4 py-6 space-y-4">
    <h1 class="text-xl font-semibold text-gray-900">Borrow request #{{ $req->id }}</h1>
    <p class="muted">Signed in by email link as <span class="font-medium">{{ $email }}</span>. No login needed.</p>
    <x-flash />

    @include('admin.loans.partials.request-summary')

    @if ($req->status === 'pending')
        <div class="card card-pad flex flex-wrap items-start gap-4 text-sm" x-data="{ rejecting: false }">
            <form method="POST" action="{{ request()->fullUrl() }}">
                @csrf
                <input type="hidden" name="decision" value="approve">
                <button class="btn-success">Approve request</button>
            </form>
            <button type="button" class="btn-ghost-danger" x-show="! rejecting" @click="rejecting = true">Reject…</button>
            <form method="POST" action="{{ request()->fullUrl() }}" class="flex-1 min-w-64 space-y-2" x-show="rejecting" x-cloak>
                @csrf
                <input type="hidden" name="decision" value="reject">
                <label for="reason" class="block text-gray-800">Reason (shown to the borrower)</label>
                <textarea id="reason" name="reason" rows="2" maxlength="500" required class="field">{{ old('reason') }}</textarea>
                <button class="btn-danger">Reject request</button>
            </form>
        </div>
    @else
        <p class="text-sm text-gray-600">Already {{ $req->status }}@if ($req->decider) by {{ $req->decider->name }}@endif @if ($req->decided_at) on {{ $req->decided_at->uiDateTime() }}@endif. Nothing more to do.</p>
    @endif
</main>
</body>
</html>
