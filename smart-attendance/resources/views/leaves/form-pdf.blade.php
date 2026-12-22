{{-- The leave form as a PDF (dompdf), attached to the employee's "Leave approved" email. Same layout and wording as
     the paper / on-screen form (leaves/form). Rendered on the server only, never served as a page, so the inline CSS
     here is not subject to the browser's Content-Security-Policy. Signatures are embedded as data: images. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { size: A4 portrait; margin: 14mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #111827; }
    .right { text-align: right; } .center { text-align: center; } .muted { color: #6b7280; font-size: 9px; }
    h1 { text-align: center; font-size: 15px; text-transform: uppercase; letter-spacing: 1px; margin: 4px 0 12px; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; padding: 3px 4px; }
    .tick { display: inline-block; width: 11px; height: 11px; border: 1.5px solid #1f2937; text-align: center; font-size: 9px; line-height: 11px; font-weight: bold; margin-right: 6px; }
    .bar { border: 2px solid #1f2937; background: #f9fafb; text-align: center; font-weight: bold; padding: 3px; letter-spacing: 1px; margin: 12px 0; }
    .line { border-bottom: 1px solid #6b7280; min-height: 14px; }
    .box { border: 2px solid #1f2937; padding: 6px; margin-top: 8px; }
    .num { display: inline-block; width: 40px; height: 20px; border: 2px solid #1f2937; text-align: center; font-weight: bold; line-height: 20px; margin-right: 6px; }
    .on { text-decoration: underline; } .off { text-decoration: line-through; color: #9ca3af; }
    .sig { height: 50px; }
</style>
</head>
<body>
@php
    $tick = fn (bool $on) => '<span class="tick">'.($on ? 'X' : '&nbsp;').'</span>';
    $img = fn (?string $who) => $who ? \App\Services\LeaveApprovalService::signatureDataUrl($leave->signaturePath($who)) : null;
@endphp
<div class="right muted">Updated: Jan-2021</div>
<h1>{{ config('attendance.leave.group_name') }}</h1>

<table>
    <tr>
        <td width="50%">
            @foreach (config('attendance.leave.companies') as $c)<div>{!! $tick($leave->company === $c) !!}{{ $c }}</div>@endforeach
            <div style="margin-top:6px">{!! $tick($leave->key_holder_id !== null) !!}Key Holder</div>
            <div class="line">{{ $leave->keyHolder?->label() }}</div>
        </td>
        <td width="50%">
            @foreach ($typeLabels as $key => $label)
                @continue($key === 'other' && $leave->type !== 'other')
                <div>{!! $tick($leave->type === $key) !!}{{ $label }}@if (in_array($key, \App\Models\Leave::PROOF_TYPES, true)) <span class="muted">(attached document)</span>@endif</div>
            @endforeach
        </td>
    </tr>
</table>

<div class="bar">LEAVE FORM</div>

<table>
    <tr><td width="18%"><b>Applicant:</b></td><td width="32%" class="line">{{ $leave->user->label() }}</td>
        <td width="18%"><b>Date Applied:</b></td><td width="32%" class="line">{{ $leave->created_at?->uiDate() }}</td></tr>
    <tr><td><b>Position:</b></td><td class="line">{{ $leave->user->position }}</td>
        <td><b>Date(s) of Leave:</b></td><td class="line">{{ $leave->start_date->uiDate() }}@if (! $leave->start_date->isSameDay($leave->end_date)) - {{ $leave->end_date->uiDate() }}@endif</td></tr>
    <tr><td><b>No of days applied:</b></td><td class="line">{{ $leave->days }} working day(s)</td><td></td><td></td></tr>
    <tr><td><b>Reason:</b></td><td colspan="3" class="line">{{ $leave->note }}</td></tr>
</table>

<ul style="font-size:9.5px">
    <li>Dates qualified are based on {{ config('attendance.leave.notice_days') }} days notice from the date application being submitted to Admin &amp; HR Department.</li>
    <li>To send email to the entire office colleague 1 day before going on leave.</li>
</ul>

<table>
    <tr>
        <td width="55%">
            <div class="sig line">@if ($s = $img($leave->applicant_signature ? 'applicant' : null))<img src="{{ $s }}" height="48">@endif</div>
            <div class="muted">(Signature of Applicant)</div>
            @foreach ($leave->approvalBoxes() as $box)
                <div class="box">
                    <b>{{ $box['title'] }}</b><br>
                    <b><span class="{{ $box['decision'] === 'approved' ? 'on' : ($box['decision'] ? 'off' : '') }}">APPROVED</span> /
                    <span class="{{ $box['decision'] === 'rejected' ? 'on' : ($box['decision'] ? 'off' : '') }}">NOT APPROVED</span></b>
                    @if ($loop->first)<span class="muted">(REFER TO KEY HOLDER)</span>@endif
                    <div class="sig">@if ($s = $img($box['sig']))<img src="{{ $s }}" height="48">@endif</div>
                    @if (! empty($box['skipped']))<div class="muted">Not needed: Management approved directly</div>@endif
                    @if ($box['decision'])<div class="muted">{{ $box['name'] }}@if ($box['note']) - {{ $box['note'] }}@endif</div>@endif
                    <div>Date: {{ $box['decision'] ? $box['date']?->uiDate() : '' }}</div>
                </div>
            @endforeach
        </td>
        <td width="45%">
            @foreach ([['Annual Leave Entitlement', $balance['entitlement']], ['Annual Leave Taken', $balance['taken']],
                       ['Annual Leave Balance', $balance['balance']], ['No of Medical Leave Taken', $balance['medical']]] as [$label, $value])
                <div style="margin-bottom:8px"><span class="num">{{ $value ?? '' }}</span>{{ $label }}</div>
            @endforeach
            <div class="muted">Approved leave in {{ $balance['year'] }}.</div>
        </td>
    </tr>
</table>
</body>
</html>
