{{-- R15 no-login "Review and sign" page (LeaveApprovalController). No menu and no link into the app. No inline
     script or style: the signature box is resources/js/leave-sign.js in the built app.js. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="format-detection" content="telephone=no">
    <title>Leave approval{{ $stepLabel ? ' ('.$stepLabel.')' : '' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="font-sans antialiased bg-gray-50 text-gray-900">
<main class="max-w-lg mx-auto px-4 py-5 space-y-4" data-testid="leave-approval">
    <h1 class="text-lg font-semibold">Leave approval{{ $stepLabel ? ' ('.$stepLabel.')' : '' }}</h1>

    @if ($done)
        <p class="rounded-xl bg-green-50 text-green-800 p-4" role="status" data-testid="approval-done">{{ $done }}</p>
    @elseif ($problem)
        <p class="rounded-xl bg-amber-50 text-amber-900 p-4" role="status" data-testid="approval-problem">{{ $problem }}</p>
    @else
        <p class="text-sm text-gray-600">For {{ $email }}. No login needed.</p>

        <dl class="bg-white rounded-xl shadow-sm p-4 text-sm grid grid-cols-[8rem_1fr] gap-x-3 gap-y-2">
            @foreach ($summary as $label => $value)
                <dt class="text-gray-500">{{ $label }}</dt><dd class="break-words">{{ $value }}</dd>
            @endforeach
        </dl>

        @if ($leave->hod_decided_at)
            <div class="bg-white rounded-xl shadow-sm p-4 text-sm space-y-1" data-testid="hod-approved">
                <div><span class="text-gray-500">HOD approved:</span> {{ $leave->hod_name }}, {{ $leave->hod_decided_at->format('D d M Y, H:i') }}</div>
                @if ($leave->hod_comment)<div><span class="text-gray-500">Comment:</span> {{ $leave->hod_comment }}</div>@endif
                @if ($hodSignature)<img src="{{ $hodSignature }}" alt="HOD signature" class="h-16">@endif
            </div>
        @endif

        @if ($errors->any())
            <div class="rounded-xl bg-red-50 text-red-800 p-3 text-sm" role="alert">
                @foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach
            </div>
        @endif

        <form method="POST" action="{{ request()->fullUrl() }}" class="bg-white rounded-xl shadow-sm p-4 space-y-3" data-leave-sign>
            @csrf
            <div class="flex items-center justify-between">
                <span class="font-medium text-sm" id="sig-label">Your signature</span>
                <button type="button" data-sign-clear class="text-sm text-indigo-700 underline px-2 py-1">Clear</button>
            </div>
            <canvas data-sign-canvas class="block w-full h-44 rounded-lg border-2 border-dashed border-gray-300 bg-white touch-none select-none"
                role="img" aria-labelledby="sig-label"></canvas>
            <input type="hidden" name="sign" value="">
            <p class="text-xs text-gray-500" data-sign-help>Sign with your finger or mouse inside the box. Needed to approve.</p>

            <label class="block text-sm">
                <span class="font-medium">Comment</span> <span class="text-gray-500">(optional to approve, required to reject)</span>
                <textarea name="comment" rows="2" maxlength="500" class="mt-1 w-full rounded-lg border-gray-300 text-base">{{ old('comment') }}</textarea>
            </label>

            <div class="grid grid-cols-2 gap-3">
                <button name="decision" value="approve" class="py-3 rounded-xl bg-green-600 text-white font-semibold text-base">Approve</button>
                <button name="decision" value="reject" class="py-3 rounded-xl bg-red-600 text-white font-semibold text-base">Reject</button>
            </div>
        </form>
        <p class="text-xs text-gray-500">The first person to decide wins. This link works once and expires after {{ \App\Services\LeaveApprovalService::LINK_DAYS }} days.</p>
    @endif
</main>
</body>
</html>
