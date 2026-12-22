<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Leave records
            @if ($pending)
                <a href="{{ route('admin.leaves.index', ['status' => 'pending']) }}" class="ms-2 inline-flex items-center px-2 py-0.5 rounded-full bg-amber-500 text-white text-sm align-middle" data-testid="leave-pending-badge">{{ $pending }} pending</a>
            @endif
        </h2>
    </x-slot>

    @php
        $field = 'rounded-lg border-gray-300 text-sm';
        $badge = ['pending' => 'bg-yellow-100 text-yellow-800', 'approved' => 'bg-green-100 text-green-800',
                  'rejected' => 'bg-red-100 text-red-800', 'cancelled' => 'bg-gray-200 text-gray-700'];
    @endphp

    <div class="py-6">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin.leave-board._tabs', ['tab' => 'records'])
            <x-flash />

            <form method="GET" class="bg-white shadow rounded-xl p-4 flex flex-wrap gap-2" data-testid="leave-filters">
                <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or employee ID" class="{{ $field }} flex-1 min-w-[10rem]" aria-label="Search">
                <select name="status" class="{{ $field }}" aria-label="Filter status">
                    <option value="">All statuses</option>
                    @foreach (\App\Models\Leave::STATUSES as $s)
                        <option value="{{ $s }}" @selected(request('status') === $s)>{{ ucfirst($s) }}</option>
                    @endforeach
                </select>
                <select name="type" class="{{ $field }}" aria-label="Filter leave type">
                    <option value="">All types</option>
                    @foreach ($typeLabels as $key => $label)
                        <option value="{{ $key }}" @selected(request('type') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <select name="user_id" class="{{ $field }} max-w-[14rem]" aria-label="Filter employee" data-autosubmit>
                    <option value="">All employees</option>
                    @foreach ($people as $e)
                        <option value="{{ $e->id }}" @selected(request('user_id') == $e->id)>{{ $e->name }} ({{ $e->employee_id }})</option>
                    @endforeach
                </select>
                <input type="month" name="month" value="{{ request('month') }}" class="{{ $field }}" aria-label="Filter month">
                <button class="px-4 py-2 bg-gray-800 text-white rounded-lg text-sm">Filter</button>
                <a href="{{ route('admin.leaves.index') }}" class="px-4 py-2 border rounded-lg text-sm">Reset</a>
                <a href="{{ route('admin.leaves.export', request()->query()) }}" class="px-4 py-2 border rounded-lg text-sm" data-testid="leave-export">Export CSV</a>
                <a href="{{ route('admin.leaves.calendar', ['month' => request('month')]) }}" class="px-4 py-2 border rounded-lg text-sm">Calendar</a>
            </form>

            <details class="bg-white shadow rounded-xl text-sm" data-testid="record-leave" @if (old('start_date')) open @endif>
                <summary class="inline-flex items-center px-4 py-2 m-3 bg-indigo-600 text-white rounded-lg cursor-pointer list-none">+ Record leave</summary>
            <form method="POST" action="{{ route('admin.leaves.store') }}" class="px-4 pb-4 space-y-3">
                @csrf
                <div class="grid sm:grid-cols-6 gap-2">
                    <select name="user_id" class="{{ $field }} sm:col-span-2" required aria-label="Employee">
                        <option value="">Employee...</option>
                        @foreach ($employees as $e)
                            <option value="{{ $e->id }}" @selected(old('user_id') == $e->id)>{{ $e->name }} ({{ $e->employee_id }})</option>
                        @endforeach
                    </select>
                    <select name="type" class="{{ $field }}" aria-label="Type">
                        @foreach ($typeChoices as $key => $label)
                            <option value="{{ $key }}" @selected(old('type') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <input type="date" name="start_date" value="{{ old('start_date') }}" class="{{ $field }}" required aria-label="Start date">
                    <input type="date" name="end_date" value="{{ old('end_date') }}" class="{{ $field }}" required aria-label="End date">
                    <select name="status" class="{{ $field }}" aria-label="Status">
                        <option value="pending">Pending</option>
                        <option value="approved">Approved</option>
                    </select>
                </div>
                <div class="flex gap-2">
                    <input name="note" value="{{ old('note') }}" placeholder="Note (optional)" class="{{ $field }} flex-1" aria-label="Note">
                    <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
                </div>
            </form>
            </details>


            @php($canDelete = auth()->user()->hasRole('Super Admin'))
            @if ($canDelete && $leaves->isNotEmpty())
                {{-- Super Admin: tick leave below, then delete them for good (gone from the roster too). --}}
                <form id="bulk-delete" method="POST" action="{{ route('admin.leaves.destroy-many') }}" class="flex flex-wrap items-center gap-2 text-sm px-4 sm:px-0"
                      data-confirm="Delete the ticked leave records permanently? They disappear from Leave records and the leave roster. This cannot be undone." data-testid="bulk-delete">
                    @csrf
                    <input name="reason" required minlength="3" maxlength="500" placeholder="Reason to delete the ticked leave" class="flex-1 min-w-48 rounded-lg border-gray-300 text-sm" aria-label="Reason to delete">
                    <button class="px-4 py-2 rounded-lg bg-red-700 text-white">Delete ticked</button>
                </form>
            @endif

            <div class="bg-white shadow rounded-xl divide-y">
                @forelse ($leaves as $leave)
                    <div class="p-5 space-y-2 text-base">
                        <div class="flex flex-wrap items-center gap-3">
                            @if ($canDelete)
                                <input type="checkbox" name="ids[]" value="{{ $leave->id }}" form="bulk-delete" class="rounded w-5 h-5" aria-label="Tick to delete this leave">
                            @endif
                            <span class="text-lg font-semibold text-gray-900">{{ $leave->user->department?->name ?? 'No department' }} - {{ $leave->user->label() }}
                                <span class="text-gray-400">&rsaquo;</span> <span class="text-indigo-700">{{ $typeLabels[$leave->type] ?? ucfirst($leave->type) }}</span></span>
                            <a href="{{ route('leaves.form', $leave) }}" class="ms-auto text-indigo-700 underline">Form</a>
                            <a href="{{ route('leaves.form.pdf', [$leave, 'download' => 1]) }}" class="text-indigo-700 underline">PDF</a>
                        </div>
                        <div class="flex flex-wrap items-center gap-3 text-gray-700">
                            <span>{{ $leave->start_date->uiDate() }} &ndash; {{ $leave->end_date->uiDate() }}</span>
                            @if ($leave->days !== null) <span class="text-gray-500">{{ $leave->days }} working day(s)</span> @endif
                            <x-status-badge :status="$leave->status" />
                            @if ($leave->shortNotice() && $leave->status === 'pending')
                                <span class="badge bg-red-50 text-red-800 ring-red-600/30" title="Annual leave needs {{ config('attendance.leave.notice_days') }} days' notice">Short notice: {{ max($leave->noticeDays(), 0) }} day(s)</span>
                            @endif
                            @if ($leave->approver)
                                <span class="text-gray-500">by {{ $leave->approver->name }}@if ($leave->decided_at) on {{ $leave->decided_at->uiDateTime() }}@endif</span>
                            @endif
                        </div>
                        @if ($leave->note)
                            <div class="text-gray-600"><span class="text-gray-500">Reason:</span> {{ $leave->note }}</div>
                        @endif
                        @if ($leave->decision_reason)
                            <div class="text-gray-600"><span class="text-gray-500">Decision note:</span> {{ $leave->decision_reason }}</div>
                        @endif
                        @if ($leave->missingProof())
                            <div><span class="badge bg-amber-50 text-amber-800 ring-amber-600/30">No document yet</span>
                                <span class="text-gray-500">the employee can add it from My leave; you get an email when it arrives</span></div>
                        @endif
                        @if ($leave->attachments)
                            <div class="flex flex-wrap gap-2">
                                <span class="text-gray-500">Proof:</span>
                                @foreach ($leave->attachments as $i => $file)
                                    <a href="{{ route('leaves.proof', [$leave, $i]) }}" target="_blank" rel="noopener" class="text-indigo-700 underline">{{ $file['name'] }}</a>
                                @endforeach
                            </div>
                        @endif
                        {{-- Nobody decides their own request (checked again on the server). --}}
                        @php($own = (int) $leave->user_id === (int) auth()->id())
                        @php($available = collect($actions)->filter(fn ($t) => in_array($leave->status, $t[0], true))->keys()->reject(fn ($a) => $own && $a !== 'cancel'))
                        @if ($leave->applicant_signature && $leave->status === 'pending' && ! $own)
                            {{-- Signed forms are approved on the form itself, with the approver's signature. --}}
                            <div class="flex flex-wrap gap-2">
                                <a href="{{ route('leaves.form', $leave) }}" class="inline-block px-3 py-2 rounded-lg bg-indigo-600 text-white" data-testid="review-leave">Review &amp; sign</a>
                                {{-- Super Admin (Management): sign the final approval on the form without waiting for the HOD. --}}
                                @if (app(\App\Services\LeaveApprovalService::class)->canApproveDirectly($leave, auth()->user()))
                                    <a href="{{ route('leaves.form', $leave) }}#decide" class="inline-block px-3 py-2 rounded-lg bg-green-600 text-white" data-testid="approve-direct-link">Approve directly (skip HOD)</a>
                                @endif
                            </div>
                        @elseif ($available->isNotEmpty())
                            <form method="POST" class="flex flex-wrap gap-2" action="{{ route('admin.leaves.transition', [$leave, $available->first()]) }}">
                                @csrf
                                <input name="reason" placeholder="Reason (needed to reject or cancel; saved in the audit log)" class="{{ $field }} flex-1 min-w-[12rem]" aria-label="Reason">
                                @foreach ($available as $a)
                                    <button type="submit" formaction="{{ route('admin.leaves.transition', [$leave, $a]) }}"
                                        class="px-3 py-2 rounded-lg text-white {{ $a === 'approve' ? 'bg-green-600' : ($a === 'reject' ? 'bg-red-600' : 'bg-gray-600') }}">
                                        {{ ucfirst($a) }}
                                    </button>
                                @endforeach
                            </form>
                        @endif
                    </div>
                @empty
                    <div class="p-6 text-center text-gray-500 text-sm">No leave records.</div>
                @endforelse
            </div>

            {{ $leaves->links() }}
        </div>
    </div>
</x-app-layout>
