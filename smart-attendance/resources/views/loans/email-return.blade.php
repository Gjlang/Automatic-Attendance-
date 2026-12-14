{{-- No-login confirm / decline page for a return the borrower reported (EmailDecisionController). Opening it changes nothing. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Return of {{ $loan->asset->code }} · {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="font-sans antialiased bg-gray-50">
<main class="max-w-3xl mx-auto px-4 py-6 space-y-4">
    <h1 class="text-xl font-semibold text-gray-900">Return of {{ $loan->asset->code }} · {{ $loan->asset->name }}</h1>
    <p class="muted">Signed in by email link as <span class="font-medium">{{ $email }}</span>. No login needed.</p>
    <x-flash />

    <div class="card card-pad text-sm space-y-1">
        <div>Borrower: <span class="font-medium">{{ $loan->user->name }}</span>@if ($loan->user->department) ({{ $loan->user->department->name }})@endif</div>
        <div>Borrowed: {{ $loan->date_out->uiDate() }} to {{ $loan->expected_return->uiDate() }}</div>
        @if ($loan->returned_on)
            <div>Borrower says returned on: <span class="font-medium">{{ $loan->returned_on->uiDate() }}</span>
                @if ($loan->isLate()) <span class="text-red-800">({{ $loan->daysLate() }} day(s) late)</span> @endif</div>
        @endif
        <div>Status: <x-asset-status :status="$loan->displayStatus()" /></div>
    </div>

    @if ($loan->returnRequested())
        <div class="card card-pad flex flex-wrap gap-4 text-sm">
            <form method="POST" action="{{ request()->fullUrl() }}">
                @csrf
                <input type="hidden" name="decision" value="confirm">
                <button class="btn-success">Yes, the item is back</button>
            </form>
            <form method="POST" action="{{ request()->fullUrl() }}" data-confirm="The item stays on loan and the borrower is told. Continue?">
                @csrf
                <input type="hidden" name="decision" value="decline">
                <button class="btn-ghost-danger">Not back yet</button>
            </form>
        </div>
    @else
        <p class="text-sm text-gray-600">Nothing to confirm: {{ $loan->status === 'returned' ? 'this return was already confirmed.' : 'there is no reported return for this loan.' }}</p>
    @endif
</main>
</body>
</html>
