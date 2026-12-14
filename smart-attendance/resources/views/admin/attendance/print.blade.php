<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }} · Monthly attendance {{ $month->format('F Y') }}</title>
    {{-- A4 landscape, every day of the month on one page width. No photos, scores, coordinates or file paths here. --}}
    <style>
        @page { size: A4 landscape; margin: 7mm 6mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 7pt; color: #111; margin: 0; }
        h1 { font-size: 12pt; margin: 0 0 1mm; }
        .meta { color: #444; margin-bottom: 2mm; }
        .meta span + span::before { content: " · "; }
        table.grid { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .grid th, .grid td { border: 0.2mm solid #999; padding: 0.4mm 0.3mm; vertical-align: middle; overflow: hidden; }
        .grid thead { display: table-header-group; } /* repeated on every printed page */
        .grid tr { break-inside: avoid; page-break-inside: avoid; } /* never split an employee */
        .grid th { background: #eee; font-weight: bold; font-size: 6pt; }
        .grid .who { text-align: left; font-size: 6.5pt; word-wrap: break-word; }
        .grid .d { text-align: center; font-size: 5.6pt; line-height: 1.15; white-space: nowrap; }
        .grid .d span { display: block; }
        .grid .sum { text-align: center; font-size: 6.5pt; font-weight: bold; }
        .grid th.sum { white-space: normal; word-break: normal; }
        .shade { background: #e9e9e9; }
        .mark { font-weight: bold; font-size: 6.5pt; }
        .shade, .grid th { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .totals { margin-top: 2mm; border-collapse: collapse; }
        .totals td { border: 0.2mm solid #999; padding: 0.6mm 2mm; font-size: 7pt; }
        .totals td:last-child { font-weight: bold; text-align: right; }
        .legend { margin-top: 1.5mm; color: #444; font-size: 6.5pt; }
        .toolbar { padding: 8px; background: #f5f5f5; border-bottom: 1px solid #ddd; display: flex; gap: 8px; align-items: center; font-size: 13px; }
        .toolbar button, .toolbar a { padding: 6px 12px; border: 1px solid #999; border-radius: 6px; background: #fff; color: #111; text-decoration: none; cursor: pointer; }
        .page { padding: 4mm; overflow-x: auto; }
        @media screen { table.grid { min-width: 1100px; } } /* on a phone the preview scrolls sideways instead of squashing the days */
        @media print { .toolbar { display: none; } .page { padding: 0; overflow: visible; } }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" data-print>Print</button>
        <a href="{{ $backUrl }}">Back to attendance</a>
        <span>In Chrome: Layout "Landscape", and tick "Background graphics" under More settings for the grey days.</span>
    </div>

    <div class="page">
        <h1>{{ config('app.name') }} · Monthly attendance · {{ $month->format('F Y') }}</h1>
        <div class="meta">
            <span>{{ $from->uiDate() }} to {{ $to->uiDate() }}</span>
            @forelse ($filters as $k => $v)<span>{{ $k }}: {{ $v }}</span>@empty<span>All employees</span>@endforelse
            <span>Generated {{ $generatedAt->uiDateTime() }}</span>
        </div>

        <table class="grid">
            <colgroup>
                <col style="width: 24mm"><col style="width: 13mm"><col style="width: 16mm">
                @foreach ($dates as $d)<col>@endforeach
                <col style="width: 9mm"><col style="width: 7mm"><col style="width: 8.5mm"><col style="width: 8mm">
            </colgroup>
            <thead>
                <tr>
                    <th class="who">Employee</th>
                    <th class="who">ID</th>
                    <th class="who">Department</th>
                    @foreach ($dates as $d)
                        <th @class(['d', 'shade' => $d->isWeekend()])>{{ $d->format('j') }}<br>{{ substr($d->format('D'), 0, 2) }}</th>
                    @endforeach
                    <th class="sum">Present</th>
                    <th class="sum">Late</th>
                    <th class="sum">Absent</th>
                    <th class="sum">Leave</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($employees as $e)
                    <tr>
                        <td class="who">{{ $e['name'] }}</td>
                        <td class="who">{{ $e['employee_id'] }}</td>
                        <td class="who">{{ $e['department'] }}</td>
                        @foreach ($dates as $d)
                            @php($c = $e['cells'][$d->toDateString()] ?? null)
                            <td @class(['d', 'shade' => $c ? $c['shade'] : $d->isWeekend()])>
                                @if ($c && ($c['in'] || $c['out']))
                                    <span>{{ $c['in'] ?? '–' }}</span><span>{{ $c['out'] ?? '–' }}</span>
                                @elseif ($c && $c['mark'])
                                    <span class="mark">{{ $c['mark'] }}</span>
                                @endif
                            </td>
                        @endforeach
                        <td class="sum">{{ $e['summary']['attended'] }}</td>
                        <td class="sum">{{ $e['summary']['late'] }}</td>
                        <td class="sum">{{ $e['summary']['absent'] }}</td>
                        <td class="sum">{{ $e['summary']['leave'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ count($dates) + 7 }}" class="who">No employees match these filters.</td></tr>
                @endforelse
            </tbody>
        </table>

        <table class="totals">
            @foreach ($totals as $label => $value)<tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>@endforeach
        </table>

        <div class="legend">
            Each day: top = check-in, bottom = check-out (– = none). L = leave, H = public holiday. Grey = weekend, day off, holiday or leave.
            Present / Late / Absent / Leave = number of days, counted as in Reports &gt; Monthly attendance.
        </div>
    </div>

    @if (request()->boolean('autoprint'))
        <script nonce="{{ Vite::cspNonce() }}">window.addEventListener('load', () => window.print());</script>
    @endif
<script nonce="{{ Vite::cspNonce() }}">document.querySelectorAll('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));</script>
</body>
</html>
