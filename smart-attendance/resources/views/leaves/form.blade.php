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
    $tick = fn (bool $on) => '<span class="inline-flex items-center justify-center w-4 h-4 rounded shrink-0 text-[10px] font-bold '.($on ? 'bg-indigo-600 text-white' : 'ring-1 ring-gray-300').'">'.($on ? '✓' : '&nbsp;').'</span>';
    $line = 'border-b border-gray-200 min-h-[1.5rem] px-1';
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
        <header class="flex items-end justify-between border-b-2 border-indigo-600 pb-3">
            <div>
                <h1 class="text-xl font-bold uppercase tracking-wide">{{ config('attendance.leave.group_name') }}</h1>
                <div class="text-indigo-700 font-semibold tracking-[0.2em]">LEAVE FORM</div>
            </div>
            <div class="text-right text-xs text-gray-500">Updated: Jan-2021<br>Applied {{ $leave->created_at?->uiDate() }}</div>
        </header>

        <section class="grid grid-cols-2 gap-6">
            <div>
                <div class="text-[11px] uppercase tracking-wider text-gray-500 mb-1">Company</div>
                <div class="space-y-1">
                    @foreach (config('attendance.leave.companies') as $c)
                        <div class="flex items-center gap-2 {{ $leave->company === $c ? 'font-semibold' : 'text-gray-500' }}">{!! $tick($leave->company === $c) !!} {{ $c }}</div>
                    @endforeach
                </div>
            </div>
            <div>
                <div class="text-[11px] uppercase tracking-wider text-gray-500 mb-1">Type of leave</div>
                <div class="grid grid-cols-2 gap-x-3 gap-y-1">
                    @foreach ($typeLabels as $key => $label)
                        @continue($key === 'other' && $leave->type !== 'other')
                        <div class="flex items-start gap-2 {{ $leave->type === $key ? 'font-semibold' : 'text-gray-500' }}">{!! $tick($leave->type === $key) !!}
                            <span>{{ $label }}@if (in_array($key, $proofTypes, true))<span class="block text-[10px] font-normal text-gray-400">(attached document)</span>@endif</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="grid grid-cols-[auto_1fr_auto_1fr] gap-x-3 gap-y-3 items-end">
            <span class="text-gray-500">Applicant</span><span class="{{ $line }} font-medium">{{ $leave->user->label() }}</span>
            <span class="text-gray-500">Position</span><span class="{{ $line }}">{{ $leave->user->position }}</span>
            <span class="text-gray-500">Date(s) of leave</span>
            <span class="{{ $line }} font-medium">{{ $leave->start_date->uiDate() }}@if (! $leave->start_date->isSameDay($leave->end_date)) &ndash; {{ $leave->end_date->uiDate() }}@endif</span>
            <span class="text-gray-500">No of days applied</span><span class="{{ $line }}">{{ $leave->days }} working day(s)</span>
            <span class="text-gray-500">Office key holder</span><span class="{{ $line }}">{{ $leave->keyHolder?->label() ?? '–' }}</span>
            <span class="text-gray-500">Date applied</span><span class="{{ $line }}">{{ $leave->created_at?->uiDate() }}</span>
            <span class="text-gray-500">Reason</span><span class="{{ $line }} col-span-3">{{ $leave->note }}</span>
        </section>

        <ul class="list-disc ms-5 text-xs text-gray-600 space-y-0.5">
            <li>Dates qualified are based on {{ config('attendance.leave.notice_days') }} days notice from the date application being submitted to Admin &amp; HR Department.
                @if ($leave->shortNotice())
                    <strong class="text-red-700" data-testid="short-notice">Short notice: {{ max($leave->noticeDays(), 0) }} day(s).</strong>
                @endif
            </li>
            <li>To send email to the entire office colleague 1 day before going on leave.</li>
        </ul>

        <section class="grid grid-cols-4 gap-3 text-center">
            @foreach ([['Annual leave entitlement', $balance['entitlement']], ['Annual leave taken', $balance['taken']],
                       ['Annual leave balance', $balance['balance']], ['Medical leave taken', $balance['medical']]] as [$label, $value])
                <div class="rounded-lg bg-gray-50 ring-1 ring-gray-200 py-2">
                    <div class="text-lg font-bold">{{ $value ?? '–' }}</div>
                    <div class="text-[11px] text-gray-500">{{ $label }}</div>
                </div>
            @endforeach
        </section>
        <div class="text-[10px] text-gray-400 -mt-3">Approved leave in {{ $balance['year'] }}.</div>

        @php($pill = fn (?string $d) => match ($d) { 'approved' => ['APPROVED', 'bg-green-100 text-green-800'], 'rejected' => ['NOT APPROVED', 'bg-red-100 text-red-800'], default => ['PENDING', 'bg-gray-100 text-gray-500'] })
        <section class="grid gap-3 {{ count($boxes) > 1 ? 'grid-cols-3' : 'grid-cols-2' }}">
            <div class="rounded-lg ring-1 ring-gray-200 p-3 flex flex-col">
                <div class="text-[11px] uppercase tracking-wider text-gray-500">Applicant</div>
                <div class="h-16 flex items-end">
                    @if ($leave->applicant_signature)
                        <img src="{{ route('leaves.signature', [$leave, 'applicant']) }}" alt="Signature of {{ $leave->user->name }}" class="max-h-16">
                    @endif
                </div>
                <div class="border-t border-gray-300 pt-1 text-xs">{{ $leave->user->name }} · {{ $leave->created_at?->uiDate() }}</div>
            </div>
            @foreach ($boxes as $box)
                @php([$word, $cls] = $pill($box['decision'] ?: null))
                <div class="rounded-lg ring-1 ring-gray-200 p-3 flex flex-col" data-testid="{{ $box['testid'] }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] uppercase tracking-wider text-gray-500">{{ $box['title'] }}</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold {{ $cls }}">{{ ! empty($box['skipped']) ? 'NOT NEEDED' : $word }}</span>
                    </div>
                    @if ($loop->first)<div class="text-[10px] text-gray-400">(Refer to key holder)</div>@endif
                    <div class="h-16 flex items-end">
                        @if ($box['sig'])
                            <img src="{{ route('leaves.signature', [$leave, $box['sig']]) }}" alt="Signature of {{ $box['name'] }}" class="max-h-16">
                        @endif
                    </div>
                    <div class="border-t border-gray-300 pt-1 text-xs">
                        @if (! empty($box['skipped']))
                            Not needed: Management approved directly
                        @elseif ($box['decision'])
                            {{ $box['name'] }} · {{ $box['date']?->uiDate() }}@if ($box['note'])<span class="block text-gray-500">{{ $box['note'] }}</span>@endif
                        @else
                            <span class="text-gray-400">Name · Date</span>
                        @endif
                    </div>
                </div>
            @endforeach
        </section>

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
