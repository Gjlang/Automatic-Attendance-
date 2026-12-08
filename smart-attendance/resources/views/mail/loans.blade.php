<x-mail::message>
# {{ $greeting }}

{{ $intro }}
@if ($reason)

**Reason:** {{ $reason }}
@endif

<x-mail::panel>
@foreach ($loans as $loan)
**{{ $loan->asset->code }} · {{ $loan->asset->name }}**@if ($showBorrower) — {{ $loan->user->name }}@endif<br>
@if ($details)
Category: {{ $loan->asset->category?->name }}<br>
@endif
{{ $loan->date_out->format('d M Y') }} to {{ $loan->expected_return->format('d M Y') }}@if ($loan->returned_on)<br>Returned {{ $loan->returned_on->format('d M Y') }}@endif @if ($loan->isOverdue())<br>**{{ $loan->daysLate() }} day(s) late**@endif
@if ($details)
<br>Status: {{ ucfirst($loan->displayStatus() === 'pending' ? 'waiting for approval' : $loan->displayStatus()) }}
@endif

@endforeach
</x-mail::panel>
@if ($stock)

**Stock at the time of the request** (per category, for these dates)

<x-mail::table>
| Category | Total | Free | Requested | Free after approval |
|:--|--:|--:|--:|--:|
@foreach ($stock as $s)
| {{ $s['category'] }} | {{ $s['total'] }} | {{ $s['free'] }} | {{ $s['requested'] }} | {{ $s['free_after'] }} |
@endforeach
</x-mail::table>
@if ($stockProblem)

**Warning:** not enough free stock for these dates, or an item is no longer available{{ collect($stock)->pluck('unavailable')->flatten()->isNotEmpty() ? ' ('.collect($stock)->pluck('unavailable')->flatten()->join(', ').')' : '' }}. Check before approving.
@endif
@endif

<x-mail::button :url="$url">
{{ $actionText }}
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
