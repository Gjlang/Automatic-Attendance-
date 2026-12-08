<x-mail::message>
# {{ $greeting }}

{{ $intro }}

<x-mail::panel>
**Request #{{ $request?->id }}**<br>
Borrower: **{{ $first?->user?->name }}**@if ($first?->user?->department) ({{ $first->user->department->name }})@endif<br>
@if ($first)
Dates: {{ $first->date_out->format('D d M Y') }} to {{ $first->expected_return->format('D d M Y') }}<br>
@endif
Quantity: {{ $loans->count() }} item(s)<br>
@foreach ($loans as $loan)
- {{ $loan->asset->code }} · {{ $loan->asset->name }}@if ($loan->asset->category) ({{ $loan->asset->category->name }})@endif @if ($loan->asset->price !== null) · {{ \App\Models\Asset::money($loan->asset->price) }}@endif<br>
@endforeach
</x-mail::panel>

@if ($decideUrl)
<x-mail::button :url="$decideUrl" color="success">
Approve or reject (no login needed)
</x-mail::button>

This button is personal to you and works once, until {{ now()->addDays(max(1, (int) \App\Models\Setting::get('loan_review_link_days')))->format('d M Y') }}. Please do not forward this email.

Or [review in the app]({{ $url }}) (login needed).
@else
<x-mail::button :url="$url">
Review request
</x-mail::button>
@endif

@if ($problem)
**Warning:** not enough free stock for these dates, or an item is no longer available{{ $unavailable ? ' ('.implode(', ', $unavailable).')' : '' }}. Check before approving.

@endif
**Stock for these dates, every item** (lowest availability first; ▶ = in this request)

<x-mail::table>
| Item | Total | Available | On loan | Pending | After approval | |
|:--|--:|--:|--:|--:|--:|:--|
@foreach ($stock as $s)
| @if ($s['requested'])**▶ {{ $s['item'] }}** (asks {{ $s['requested'] }})@else{{ $s['item'] }}@endif @if ($s['price'])<br>{{ $s['price'] }}@endif | {{ $s['total'] }} | {{ $s['available'] }} | {{ $s['on_loan'] }} | {{ $s['pending'] }} | @if ($s['requested'])**{{ $s['after'] }}**@else{{ $s['after'] }}@endif | {{ $s['after'] < 0 ? 'NOT ENOUGH' : ($s['low'] ? 'LOW' : '') }} |
@endforeach
</x-mail::table>
@if ($more)

+{{ $more }} more items. [Open the Assets & Loans page]({{ $pageUrl }}#stock) for the full list.
@endif

Pending = held by other open requests. On loan = approved and not returned (overdue items stay on loan).

{{ config('app.name') }}
</x-mail::message>
