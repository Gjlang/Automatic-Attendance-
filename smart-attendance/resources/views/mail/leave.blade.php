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
{{ $leave->start_date->uiDate() }} to {{ $leave->end_date->uiDate() }} ({{ $workingDays }} working day(s), weekends and public holidays not counted)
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
