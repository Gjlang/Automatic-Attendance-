<x-mail::message>
# {{ $reminder ? 'Reminder: ' : '' }}Leave approval ({{ $stepLabel }})

@if ($reminder)
This leave request is still waiting for your decision.
@endif
{{ $leave->user->name }} asked for leave. Please review it and sign to approve, or reject it with a reason.

<x-mail::panel>
@foreach ($summary as $label => $value)
**{{ $label }}:** {{ $value }}<br>
@endforeach
</x-mail::panel>

@if ($isManagement)
<x-mail::panel>
**HOD approved:** {{ $leave->hod_name }}, {{ $leave->hod_decided_at?->format('D d M Y, H:i') }}<br>
@if ($leave->hod_comment)
**HOD comment:** {{ $leave->hod_comment }}<br>
@endif
@if ($hodSignature)
<img src="{{ $message->embedData($hodSignature, 'hod-signature.png', 'image/png') }}" alt="HOD signature" height="60">
@endif
</x-mail::panel>
@endif

<x-mail::button :url="$url">
Review and sign
</x-mail::button>

The button opens a short page where you sign with your finger or mouse. No login is needed. The link is personal, works once and expires after {{ $days }} days. The first person to decide wins; if someone else already decided, the page says so.

{{ config('app.name') }}
</x-mail::message>
