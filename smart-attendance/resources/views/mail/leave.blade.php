<x-mail::message>
# {{ $greeting }}

{{ $intro }}
@if ($decisionReason)

**Reason:** {{ $decisionReason }}
@endif

<x-mail::panel>
@if ($showEmployee)
**{{ $leave->user->name }}** ({{ $leave->user->employee_id }})<br>
@endif
Type: {{ $type }}<br>
{{ $leave->start_date->format('d M Y') }} to {{ $leave->end_date->format('d M Y') }} ({{ $leave->start_date->diffInDays($leave->end_date) + 1 }} day(s))
@if ($showEmployee && $leave->note)
<br>Reason: {{ $leave->note }}
@endif
@if ($showEmployee)
<br>Proof: {{ $proofs }} file(s), open them on the review page (login needed)
@endif
</x-mail::panel>

<x-mail::button :url="$url">
{{ $actionText }}
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
