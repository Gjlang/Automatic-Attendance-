<x-mail::message>
# {{ $greeting }}

{{ $intro }}
@if ($reason)

**Reason:** {{ $reason }}
@endif

<x-mail::panel>
@foreach ($loans as $loan)
**{{ $loan->asset->code }} · {{ $loan->asset->name }}**@if ($showBorrower) — {{ $loan->user->label() }}@endif<br>
@if ($details)
Category: {{ $loan->asset->category?->name }}<br>
@endif
{{ $loan->date_out->uiDate() }} to {{ $loan->expected_return->uiDate() }}@if ($loan->returned_on)<br>Returned {{ $loan->returned_on->uiDate() }}@endif @if ($loan->isOverdue())<br>**{{ $loan->daysLate() }} day(s) late**@endif
@if ($details)
<br>Status: {{ ucfirst($loan->displayStatus() === 'pending' ? 'waiting for approval' : $loan->displayStatus()) }}
@endif

@endforeach
</x-mail::panel>

<x-mail::button :url="$url">
{{ $actionText }}
</x-mail::button>
@if (! empty($pageUrl))

This button is personal to you. Please do not forward this email. Or [open Assets & Loans]({{ $pageUrl }}) (login needed).
@endif

{{ config('app.name') }}
</x-mail::message>
