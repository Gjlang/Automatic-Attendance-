<x-mail::message>
# Leave monitor

Week of {{ $r['week'] }}: {{ $r['summary'] }}.

## On approved leave this week
@forelse ($r['on_leave'] as $p)
- **{{ $p['name'] }}**: {{ $p['type'] }}, {{ $p['days'] }}
@empty
Nobody.
@endforelse

## Waiting for approval
@forelse ($r['pending'] as $p)
- **{{ $p['name'] }}**: {{ $p['type'] }}, {{ $p['dates'] }} ({{ $p['days'] }} day(s), sent {{ $p['sent'] }})
@empty
Nothing waiting.
@endforelse

## Low annual leave balance ({{ $r['low_threshold'] }} day(s) or less)
@forelse ($r['low_balances'] as $p)
- **{{ $p['name'] }}**: {{ $p['balance'] }} day(s) left
@empty
Nobody.
@endforelse

@if ($r['expiring'])
## Carried-forward days expiring soon
@foreach ($r['expiring'] as $p)
- **{{ $p['name'] }}**: {{ $p['days'] }} day(s) expire on {{ $p['expires'] }}
@endforeach

@endif
## Unpaid leave (no check-in) last week, {{ $r['last_week'] }}
@forelse ($r['unpaid'] as $p)
- **{{ $p['name'] }}**: {{ $p['count'] }} day(s), {{ $p['days'] }}
@empty
Nobody.
@endforelse

Unpaid leave (no check-in): a working day that is over with no check-in, no approved leave and no authorised absence. It does not use annual leave. HR can excuse a day in Corrections (authorised absence or a fixed check-in).

<x-mail::button :url="$r['board_url']">
Open the leave roster
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
