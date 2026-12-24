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
    .right { text-align: right; } .muted { color: #6b7280; font-size: 9px; }
    h1 { text-align: center; font-size: 15px; text-transform: uppercase; letter-spacing: 1px; margin: 4px 0 12px; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; padding: 3px 4px; }
    .tick { display: inline-block; width: 11px; height: 11px; border: 1.5px solid #1f2937; text-align: center; font-size: 9px; line-height: 11px; font-weight: bold; margin-right: 6px; }
    .logo { height: 18px; width: 22px; vertical-align: middle; margin-right: 6px; }
    .bar { border: 1px solid #6b7280; background: #e5e7eb; text-align: center; font-weight: bold; padding: 3px; letter-spacing: 1px; margin: 12px 0; }
    .line { border-bottom: 1px solid #6b7280; min-height: 14px; }
    .box { border: 2px solid #1f2937; padding: 6px; margin-top: 10px; }
    .num { display: inline-block; width: 40px; height: 20px; border: 2px solid #1f2937; text-align: center; font-weight: bold; line-height: 20px; margin-right: 6px; }
    .on { text-decoration: underline; } .off { text-decoration: line-through; color: #9ca3af; }
    .sig { height: 50px; } .dot { border-bottom: 1px dotted #4b5563; }
</style>
</head>
<body>
@php
    $tick = fn (bool $on) => '<span class="tick">'.($on ? 'X' : '&nbsp;').'</span>';
    $img = fn (?string $who) => $who ? \App\Services\LeaveApprovalService::signatureDataUrl($leave->signaturePath($who)) : null;
    $logo = function (int $i) { // embedded, so the PDF needs no web request
        $f = public_path('images/companies/'.(config('attendance.leave.company_logos')[$i] ?? 'x').'.png');
        return is_file($f) ? 'data:image/png;base64,'.base64_encode(file_get_contents($f)) : null;
    };
    $boxes = $leave->approvalBoxes();
    $final = in_array($leave->status, ['approved', 'rejected'], true) ? $leave->status : null;
@endphp
<div class="right muted">Updated: Jan-2021</div>
<h1>{{ config('attendance.leave.group_name') }}</h1>

<table>
    <tr>
        <td width="50%">
            @foreach (config('attendance.leave.companies') as $i => $c)
                <div style="margin-bottom:4px">{!! $tick($leave->company === $c) !!}@if ($l = $logo($i))<img src="{{ $l }}" class="logo">@endif{{ $c }}</div>
            @endforeach
            <div style="margin-top:8px">{!! $tick($leave->key_holder_id !== null) !!}Key Holder</div>
            <div class="line">{{ $leave->keyHolder?->label() }}</div>
        </td>
        <td width="50%">
            @foreach ($typeLabels as $key => $label)
                @continue($key === 'other' && $leave->type !== 'other')
                <div style="margin-bottom:3px">{!! $tick($leave->type === $key) !!}{{ $label }}@if (in_array($key, \App\Models\Leave::PROOF_TYPES, true)) <span class="muted">(attached document)</span>@endif</div>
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
        <td width="60%">
            <div class="sig line">@if ($s = $img($leave->applicant_signature ? 'applicant' : null))<img src="{{ $s }}" height="48">@endif</div>
            <div class="muted">(Signature of Applicant)</div>
            <div class="box">
                <b>HOD's / Management's Approval</b><br>
                <b><span class="{{ $final === 'approved' ? 'on' : ($final ? 'off' : '') }}">APPROVED</span> /
                <span class="{{ $final === 'rejected' ? 'on' : ($final ? 'off' : '') }}">NOT APPROVED</span></b>
                <span class="muted">(REFER TO KEY HOLDER)</span>
                <table style="margin-top:4px">
                    <tr>
                        @foreach ([$boxes[0], $boxes[1] ?? null] as $k => $box)
                            <td width="50%" style="padding:0 6px 0 0">
                                <div class="muted">{{ $k === 0 ? 'HOD' : 'Management' }}</div>
                                <div class="sig dot">@if ($box && ($s = $img($box['sig'])))<img src="{{ $s }}" height="46">@endif</div>
                                <div class="muted" style="min-height:11px">
                                    @if ($box && ! empty($box['skipped']))Not needed: Management approved directly
                                    @elseif ($box && $box['decision']){{ $box['name'] }}{{ $box['decision'] === 'rejected' ? ' (not approved)' : '' }}@if ($box['note']) - {{ $box['note'] }}@endif
                                    @endif
                                </div>
                                <div>Date: {{ $box && $box['decision'] ? $box['date']?->uiDate() : '' }}</div>
                            </td>
                        @endforeach
                    </tr>
                </table>
            </div>
        </td>
        <td width="40%" style="padding-left:12px; padding-top:20px">
            @foreach ([['Annual Leave Entitlement', $balance['entitlement']], ['Annual Leave Taken', $balance['taken']],
                       ['Annual Leave Balance', $balance['balance']], ['No of Medical Leave Taken', $balance['medical']]] as [$label, $value])
                <div style="margin-bottom:10px"><span class="num">{{ $value ?? '' }}</span>{{ $label }}</div>
            @endforeach
            <div class="muted">Approved leave in {{ $balance['year'] }}.</div>
        </td>
    </tr>
</table>
</body>
</html>
