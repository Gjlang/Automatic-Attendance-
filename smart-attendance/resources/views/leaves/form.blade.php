<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Leave form · {{ $leave->user->label() }} · {{ $leave->start_date->uiDate() }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        @page { size: A4 portrait; margin: 12mm; }
        @media print { body { background: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; } .sheet { box-shadow: none !important; border: 0 !important; margin: 0 !important; max-width: none !important; } }
    </style>
</head>
{{-- The paper "Leave Form" (Updated: Jan-2021), filled in and signed. Only the applicant and HR / Super Admin can open it. --}}
@php
    $tick = fn (bool $on) => '<span class="inline-flex items-center justify-center w-5 h-5 border-2 border-gray-800 text-xs font-bold shrink-0">'.($on ? '✓' : '&nbsp;').'</span>';
    $line = 'border-b border-gray-500 min-h-[1.5rem] px-1';
    $logos = ['integrated', 'media', 'publishing']; // public/images/companies, same order as config attendance.leave.companies
    $proofTypes = \App\Models\Leave::PROOF_TYPES;
    $decided = in_array($leave->status, ['approved', 'rejected'], true);
    $boxes = $leave->approvalBoxes(); // HOD's Approval (+ Management's Approval after an email HOD step)
@endphp
<body class="bg-gray-100 font-sans text-gray-900">
    <div class="print:hidden max-w-3xl mx-auto px-4 pt-4 flex flex-wrap items-center gap-3 text-sm">
        <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('dashboard') }}" class="text-indigo-700">&larr; Back</a>
        <x-status-badge :status="$leave->status" />
        @if ($leave->attachments)
            {{-- Letter + attachments in one PDF (the browser's own print would give the letter only). --}}
            <a href="{{ route('leaves.form.pdf', $leave) }}" target="_blank" rel="noopener" class="ms-auto px-4 py-2 rounded-lg bg-gray-800 text-white" data-testid="print-with-attachments">Print with attachments ({{ count($leave->attachments) }})</a>
        @else
            <button type="button" data-print class="ms-auto px-4 py-2 rounded-lg bg-gray-800 text-white">Print / save as PDF</button>
        @endif
        <a href="{{ route('leaves.form.pdf', [$leave, 'download' => 1]) }}" class="px-4 py-2 rounded-lg border border-gray-300 bg-white" data-testid="download-pdf">Download PDF{{ $leave->attachments ? ' (with attachments)' : '' }}</a>
    </div>

    <main class="sheet max-w-3xl mx-auto my-4 bg-white shadow rounded-xl p-8 print:p-0 text-sm print:text-[12px] space-y-5 print:space-y-3" data-testid="leave-form">
        <div class="text-right text-xs text-gray-500">Updated: Jan-2021</div>
        <h1 class="text-center text-xl font-bold uppercase tracking-wide">{{ config('attendance.leave.group_name') }}</h1>

        <div class="grid grid-cols-2 gap-6">
            <div class="space-y-2">
                @foreach (config('attendance.leave.companies') as $i => $c)
                    <div class="flex items-center gap-3">{!! $tick($leave->company === $c) !!}
                        @if ($logo = $logos[$i] ?? null)<img src="{{ asset('images/companies/'.$logo.'.png') }}" alt="" class="h-7 w-8 object-contain">@endif
                        <span>{{ $c }}</span></div>
                @endforeach
                <div class="flex items-center gap-3 pt-2">{!! $tick($leave->key_holder_id !== null) !!} Key Holder</div>
                <div class="{{ $line }}">{{ $leave->keyHolder?->label() }}</div>
            </div>
            <div class="space-y-2">
                @foreach ($typeLabels as $key => $label)
                    @continue($key === 'other' && $leave->type !== 'other')
                    <div class="flex items-start gap-3">{!! $tick($leave->type === $key) !!}
                        <span>{{ $label }} @if (in_array($key, $proofTypes, true))<span class="block text-[10px] text-gray-500">(attached document)</span>@endif</span>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="border border-gray-500 bg-gray-200 text-center font-semibold py-1 tracking-wide">LEAVE FORM</div>

        <div class="grid grid-cols-[auto_1fr_auto_1fr] gap-x-3 gap-y-4 items-end">
            <span class="font-medium">Applicant:</span><span class="{{ $line }}">{{ $leave->user->label() }}</span>
            <span class="font-medium">Date Applied:</span><span class="{{ $line }}">{{ $leave->created_at?->uiDate() }}</span>
            <span class="font-medium">Position:</span><span class="{{ $line }}">{{ $leave->user->position }}</span>
            <span class="font-medium">Date(s) of Leave:</span>
            <span class="{{ $line }}">{{ $leave->start_date->uiDate() }}@if (! $leave->start_date->isSameDay($leave->end_date)) &ndash; {{ $leave->end_date->uiDate() }}@endif</span>
            <span class="font-medium">No of days applied:</span><span class="{{ $line }}">{{ $leave->days }} working day(s)</span>
            <span></span><span></span>
        </div>
        <div class="grid grid-cols-[auto_1fr] gap-3 items-end">
            <span class="font-medium">Reason:</span><span class="{{ $line }}">{{ $leave->note }}</span>
        </div>

        <ul class="list-disc ms-6 text-xs space-y-1">
            <li>Dates qualified are based on {{ config('attendance.leave.notice_days') }} days notice from the date application being submitted to Admin &amp; HR Department.
                @if ($leave->shortNotice())
                    <strong class="text-red-700" data-testid="short-notice">Short notice: {{ max($leave->noticeDays(), 0) }} day(s).</strong>
                @endif
            </li>
            <li>To send email to the entire office colleague 1 day before going on leave.</li>
        </ul>

        <div class="grid grid-cols-[3fr_2fr] gap-6 items-start">
            <div class="space-y-4">
                <div>
                    <div class="h-16 border-b border-gray-500 flex items-end">
                        @if ($leave->applicant_signature)
                            <img src="{{ route('leaves.signature', [$leave, 'applicant']) }}" alt="Signature of {{ $leave->user->name }}" class="max-h-16">
                        @endif
                    </div>
                    <div class="text-xs mt-1">(Signature of Applicant)</div>
                </div>
                {{-- One box for both approvals, as on the paper form: HOD on the left, Management on the right. --}}
                @php($final = $decided ? $leave->status : null)
                <div class="border-2 border-gray-800 p-3 space-y-2">
                    <div class="font-semibold">HOD's / Management's Approval</div>
                    <div class="font-semibold text-xs">
                        <span class="{{ $final === 'approved' ? 'underline decoration-2' : ($final ? 'line-through text-gray-400' : '') }}">APPROVED</span> /
                        <span class="{{ $final === 'rejected' ? 'underline decoration-2' : ($final ? 'line-through text-gray-400' : '') }}">NOT APPROVED</span>
                        <span class="font-normal">(REFER TO KEY HOLDER)</span>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        @foreach ([$boxes[0], $boxes[1] ?? null] as $k => $box)
                            <div class="space-y-1" @if ($box) data-testid="{{ $box['testid'] }}" @endif>
                                <div class="text-[11px] text-gray-500">{{ $k === 0 ? 'HOD' : 'Management' }}</div>
                                <div class="h-14 border-b border-dotted border-gray-600 flex items-end">
                                    @if ($box && $box['sig'])
                                        <img src="{{ route('leaves.signature', [$leave, $box['sig']]) }}" alt="Signature of {{ $box['name'] }}" class="max-h-14">
                                    @endif
                                </div>
                                <div class="text-xs min-h-[1rem]">
                                    @if ($box && ! empty($box['skipped']))
                                        Not needed: Management approved directly
                                    @elseif ($box && $box['decision'])
                                        {{ $box['name'] }}{{ $box['decision'] === 'rejected' ? ' (not approved)' : '' }}@if ($box['note']) · {{ $box['note'] }}@endif
                                    @endif
                                </div>
                                <div class="text-xs">Date: <span class="inline-block min-w-[6rem] border-b border-dotted border-gray-600">{{ $box && $box['decision'] ? $box['date']?->uiDate() : '' }}</span></div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="space-y-4 pt-2">
                @foreach ([['Annual Leave Entitlement', $balance['entitlement']], ['Annual Leave Taken', $balance['taken']],
                           ['Annual Leave Balance', $balance['balance']], ['No of Medical Leave Taken', $balance['medical']]] as [$label, $value])
                    <div class="flex items-center gap-3">
                        <span class="inline-flex items-center justify-center w-14 h-8 border-2 border-gray-800 font-semibold">{{ $value ?? '' }}</span>
                        <span>{{ $label }}</span>
                    </div>
                @endforeach
                <div class="text-[10px] text-gray-500">Approved leave in {{ $balance['year'] }}.</div>
            </div>
        </div>

        @if ($leave->attachments)
            <div class="print:hidden text-xs flex flex-wrap gap-2">
                <span class="text-gray-500">Attached documents:</span>
                @foreach ($leave->attachments as $i => $file)
                    <a href="{{ route('leaves.proof', [$leave, $i]) }}" target="_blank" rel="noopener" class="text-indigo-700 underline">{{ $file['name'] }}</a>
                @endforeach
            </div>
        @endif
    </main>

    @include('leaves._timeline')

    {{-- HR / Super Admin: decide and sign (the paper's HOD box). Never printed. --}}
    @if ($canDecide || $canCancel || $canDelete || session('status') || $errors->any())
        <div class="print:hidden max-w-3xl mx-auto px-4 pb-10 space-y-3">
            <x-flash />
            @if ($canDecide)
                <form method="POST" action="{{ route('admin.leaves.transition', [$leave, 'approve']) }}" id="decide" class="bg-white shadow rounded-xl p-5 space-y-3 text-sm" data-testid="leave-decision">
                    @csrf
                    <h2 class="font-semibold">{{ match ($approvalStep) {
                        'hod' => 'HOD approval (step 1 of 2): after you approve, Management signs',
                        'management' => 'Management approval (final step)',
                        default => 'Approve or reject',
                    } }}</h2>
                    @if ($leave->missingProof())
                        <p class="rounded-lg bg-amber-50 text-amber-800 px-3 py-2" data-testid="no-document-yet">No document yet (e.g. the MC). You can approve now: the employee is reminded to add it from My leave, and you get an email when it arrives.</p>
                    @endif
                    <input name="reason" placeholder="Note to the employee (optional to approve, required to reject)" class="w-full rounded-lg border-gray-300 text-sm" aria-label="Decision note">
                    <x-signature-pad name="signature" label="Approver signature" />
                    <div class="flex flex-wrap gap-2">
                        <button class="px-4 py-2 rounded-lg bg-green-600 text-white">Approve and sign</button>
                        @if ($canApproveDirectly)
                            <button name="direct" value="1" data-confirm="Give the final approval now, without the HOD? The HOD's link stops working." data-testid="approve-direct"
                                class="px-4 py-2 rounded-lg bg-indigo-600 text-white">Approve directly (skip HOD), sign</button>
                        @endif
                        <button formaction="{{ route('admin.leaves.transition', [$leave, 'reject']) }}" data-confirm="Reject this leave?"
                            class="px-4 py-2 rounded-lg bg-red-600 text-white">Not approved, sign</button>
                    </div>
                </form>
            @endif
            @if ($canCancel)
                <form method="POST" action="{{ route('admin.leaves.transition', [$leave, 'cancel']) }}" class="flex flex-wrap gap-2 text-sm"
                    data-confirm="Cancel this leave?">
                    @csrf
                    <input name="reason" required placeholder="Reason to cancel" class="flex-1 rounded-lg border-gray-300 text-sm" aria-label="Reason to cancel">
                    <button class="px-4 py-2 rounded-lg bg-gray-600 text-white">Cancel leave</button>
                </form>
            @endif
            @if ($canDelete)
                {{-- Super Admin only: removes the leave from the system (Leave records, roster, Excel). --}}
                <form method="POST" action="{{ route('admin.leaves.destroy', $leave) }}" class="flex flex-wrap gap-2 text-sm" data-testid="delete-leave"
                    data-confirm="Delete this leave permanently? It disappears from Leave records and the leave roster. This cannot be undone.">
                    @csrf
                    <input name="reason" required minlength="3" placeholder="Reason to delete" class="flex-1 rounded-lg border-gray-300 text-sm" aria-label="Reason to delete">
                    <button class="px-4 py-2 rounded-lg bg-red-700 text-white">Delete leave</button>
                </form>
            @endif
        </div>
    @endif
</body>
</html>
