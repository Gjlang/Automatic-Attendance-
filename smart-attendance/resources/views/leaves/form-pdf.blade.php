{{-- The leave form as a PDF (dompdf), attached to the employee's "Leave approved" email. Same layout and wording as
     the paper / on-screen form (leaves/form). Rendered on the server only, never served as a page, so the inline CSS
     here is not subject to the browser's Content-Security-Policy. Signatures are embedded as data: images. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { size: A4 portrait; margin: 14mm 14mm 12mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11.5px; color: #111827; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; padding: 2px 4px; }
    .muted { color: #6b7280; } .faint { color: #9ca3af; } .small { font-size: 9px; }
    .cap { font-size: 9px; text-transform: uppercase; letter-spacing: 1px; color: #6b7280; padding-bottom: 3px; }
    .head td { border-bottom: 2px solid #4f46e5; padding-bottom: 6px; }
    h1 { font-size: 18px; text-transform: uppercase; letter-spacing: 1px; margin: 0; }
    .sub { color: #4338ca; font-weight: bold; letter-spacing: 3px; font-size: 11px; }
    .tick { display: inline-block; width: 10px; height: 10px; border: 1px solid #d1d5db; border-radius: 2px; text-align: center;
            font-size: 7px; line-height: 10px; color: #fff; margin-right: 5px; }
    .tick.on { background: #4f46e5; border-color: #4f46e5; font-weight: bold; }
    .on-row { font-weight: bold; } .off-row { color: #6b7280; }
    .field td { padding: 7px 4px 3px; }
    .val { border-bottom: 1px solid #e5e7eb; }
    .stat { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; text-align: center; padding: 8px 2px; }
    .stat b { font-size: 17px; display: block; }
    .card { border: 1px solid #e5e7eb; border-radius: 6px; padding: 6px; height: 140px; }
    .pill { font-size: 7.5px; font-weight: bold; padding: 1px 5px; border-radius: 8px; }
    .ok { background: #dcfce7; color: #166534; } .no { background: #fee2e2; color: #991b1b; } .wait { background: #f3f4f6; color: #6b7280; }
    .sig { height: 70px; } .foot { border-top: 1px solid #d1d5db; padding-top: 3px; font-size: 10px; }
</style>
</head>
<body>
@php
    $tick = fn (bool $on) => '<span class="tick'.($on ? ' on' : '').'">'.($on ? 'X' : '&nbsp;').'</span>';
    $img = fn (?string $who) => $who ? \App\Services\LeaveApprovalService::signatureDataUrl($leave->signaturePath($who)) : null;
    $types = collect($typeLabels)->reject(fn ($l, $k) => $k === 'other' && $leave->type !== 'other');
    $boxes = $leave->approvalBoxes();
@endphp
<table class="head"><tr>
    <td><h1>{{ config('attendance.leave.group_name') }}</h1><div class="sub">LEAVE FORM</div></td>
    <td style="text-align:right" class="muted small">Updated: Jan-2021<br>Applied {{ $leave->created_at?->uiDate() }}</td>
</tr></table>

<table style="margin-top:10px">
    <tr>
        <td width="42%">
            <div class="cap">Company</div>
            @foreach (config('attendance.leave.companies') as $c)
                <div class="{{ $leave->company === $c ? 'on-row' : 'off-row' }}" style="margin-bottom:4px">{!! $tick($leave->company === $c) !!}{{ $c }}</div>
            @endforeach
        </td>
        <td width="58%">
            <div class="cap">Type of leave</div>
            <table>
                @foreach ($types->chunk(2) as $pair)
                    <tr>
                        @foreach ($pair as $key => $label)
                            <td width="50%" style="padding:2px 0" class="{{ $leave->type === $key ? 'on-row' : 'off-row' }}">{!! $tick($leave->type === $key) !!}{{ $label }}@if (in_array($key, \App\Models\Leave::PROOF_TYPES, true)) <span class="faint small" style="font-weight:normal">(attached document)</span>@endif</td>
                        @endforeach
                    </tr>
                @endforeach
            </table>
        </td>
    </tr>
</table>

<table class="field" style="margin-top:8px">
    <tr><td width="17%" class="muted">Applicant</td><td width="33%" class="val"><b>{{ $leave->user->label() }}</b></td>
        <td width="17%" class="muted">Position</td><td width="33%" class="val">{{ $leave->user->position }}</td></tr>
    <tr><td class="muted">Date(s) of leave</td><td class="val"><b>{{ $leave->start_date->uiDate() }}@if (! $leave->start_date->isSameDay($leave->end_date)) - {{ $leave->end_date->uiDate() }}@endif</b></td>
        <td class="muted">No of days applied</td><td class="val">{{ $leave->days }} working day(s)</td></tr>
    <tr><td class="muted">Office key holder</td><td class="val">{{ $leave->keyHolder?->label() ?? '-' }}</td>
        <td class="muted">Date applied</td><td class="val">{{ $leave->created_at?->uiDate() }}</td></tr>
    <tr><td class="muted">Reason</td><td colspan="3" class="val">{{ $leave->note }}</td></tr>
</table>

<ul class="muted small" style="margin:8px 0 8px 14px; padding:0">
    <li>Dates qualified are based on {{ config('attendance.leave.notice_days') }} days notice from the date application being submitted to Admin &amp; HR Department.</li>
    <li>To send email to the entire office colleague 1 day before going on leave.</li>
</ul>

<table style="border-collapse:separate; border-spacing:6px 0; margin:0 -6px">
    <tr>
        @foreach ([['Annual leave entitlement', $balance['entitlement']], ['Annual leave taken', $balance['taken']],
                   ['Annual leave balance', $balance['balance']], ['Medical leave taken', $balance['medical']]] as [$label, $value])
            <td width="25%" class="stat"><b>{{ $value ?? '-' }}</b><span class="muted small">{{ $label }}</span></td>
        @endforeach
    </tr>
</table>
<div class="faint small" style="margin:2px 0 10px">Approved leave in {{ $balance['year'] }}.</div>

<table style="border-collapse:separate; border-spacing:6px 0; margin:0 -6px">
    <tr>
        <td class="card" width="{{ count($boxes) > 1 ? '33%' : '50%' }}">
            <div class="cap">Applicant</div>
            <div class="sig">@if ($s = $img($leave->applicant_signature ? 'applicant' : null))<img src="{{ $s }}" height="64">@endif</div>
            <div class="foot">{{ $leave->user->name }} &middot; {{ $leave->created_at?->uiDate() }}</div>
        </td>
        @foreach ($boxes as $box)
            @php([$word, $cls] = ! empty($box['skipped']) ? ['NOT NEEDED', 'wait'] : match ($box['decision'] ?: null) { 'approved' => ['APPROVED', 'ok'], 'rejected' => ['NOT APPROVED', 'no'], default => ['PENDING', 'wait'] })
            <td class="card">
                <div class="cap">{{ $box['title'] }} <span class="pill {{ $cls }}">{{ $word }}</span></div>
                @if ($loop->first)<div class="faint small">(Refer to key holder)</div>@endif
                <div class="sig">@if ($s = $img($box['sig']))<img src="{{ $s }}" height="64">@endif</div>
                <div class="foot">
                    @if (! empty($box['skipped']))Not needed: Management approved directly
                    @elseif ($box['decision']){{ $box['name'] }} &middot; {{ $box['date']?->uiDate() }}@if ($box['note'])<br><span class="muted">{{ $box['note'] }}</span>@endif
                    @else<span class="faint">Name &middot; Date</span>@endif
                </div>
            </td>
        @endforeach
    </tr>
</table>
</body>
</html>
