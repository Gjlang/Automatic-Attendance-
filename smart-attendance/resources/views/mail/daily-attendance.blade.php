<x-mail::message>
# Attendance, {{ $r['date'] }}

A snapshot at **{{ $r['at'] }}**: people who check in later are not in this list. The attached Excel ({{ $r['filename'] }}) is the same file as the dashboard's Excel button, with the Monthly and Daily tabs.

<x-mail::table>
| | |
|:--|--:|
@foreach ($r['counts'] as $label => $n)
| {{ $label }} | {{ $n }} |
@endforeach
</x-mail::table>

## Checked in
@forelse ($r['in'] as $p)
- {{ $p['time'] }} **{{ $p['name'] }}**{{ $p['late'] ? ' (late '.$p['late'].' min)' : '' }}
@empty
Nobody yet.
@endforelse

## Not checked in yet
@forelse ($r['not_in'] as $name)
- {{ $name }}
@empty
Nobody.
@endforelse

## On leave
@forelse ($r['leave'] as $name)
- {{ $name }}
@empty
Nobody.
@endforelse

{{ config('app.name') }}
</x-mail::message>
