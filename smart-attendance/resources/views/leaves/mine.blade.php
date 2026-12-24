<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight flex items-center justify-between gap-2">My leave
            <a href="{{ route('sop.index') }}" class="text-sm font-normal text-indigo-700 underline">SOP videos</a></h2>
    </x-slot>

    @php
        $field = 'mt-1 block w-full rounded-lg border-gray-300 text-sm';
        $me = auth()->user();
        $proofTypes = \App\Models\Leave::PROOF_TYPES;
        $laterTypes = \App\Models\Leave::PROOF_LATER_TYPES; // sick: the MC can be added after sending
        // "Emergency leave" button on the scan page (R23): Emergency Leave for today, the document may follow later.
        $emergency = request()->boolean('emergency') && isset($typeChoices['emergency']);
        $requiredNow = array_values(array_diff($proofTypes, $laterTypes, $emergency ? ['emergency'] : []));
    @endphp

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 space-y-4">
            <x-flash />

            {{-- On a phone the form is long: jump straight to the status of earlier forms. --}}
            @if ($leaves->total())
                <a href="#my-forms" class="flex items-center justify-between rounded-xl bg-white shadow px-4 py-3 text-sm">
                    <span>My leave forms ({{ $leaves->total() }})@if ($waiting = $leaves->where('status', 'pending')->count()) · <span class="font-medium text-amber-800">{{ $waiting }} waiting for HR</span>@endif</span>
                    <span class="text-indigo-700 underline">See status &darr;</span>
                </a>
            @endif

            @if ($emergency)
                <div class="rounded-xl bg-red-50 text-red-900 text-sm p-4" data-testid="emergency-banner">
                    <p class="font-medium">Emergency Leave for today</p>
                    <p>Give the reason and sign. It goes to the HOD, then to Management. As soon as Management approves, you can
                        check out on the Attendance page. A document can be added later from My leave forms below.</p>
                </div>
            @endif

            {{-- The paper "Leave Form", online. HR / Super Admin approve it and sign below the applicant. --}}
            <form id="apply" method="POST" action="{{ route('leaves.store') }}" enctype="multipart/form-data" class="bg-white shadow rounded-2xl p-5 space-y-4 text-sm"
                x-data="leavePreview(@js(old('type', $emergency ? 'emergency' : array_key_first($typeChoices))), @js($requiredNow),@js(route('leaves.preview')), @js(config('attendance.leave.notice_days')))"
                @change="if (['start_date', 'end_date', 'key_holder_id', 'type'].includes($event.target.name)) check()">
                @csrf
                <div class="text-center">
                    <div class="text-xs uppercase tracking-wide text-gray-500">{{ config('attendance.leave.group_name') }}</div>
                    <h3 class="text-lg font-semibold">Leave form</h3>
                </div>

                <fieldset>
                    <legend class="font-medium">Company</legend>
                    <div class="mt-1 grid sm:grid-cols-3 gap-2">
                        @foreach ($companies as $c)
                            <label class="flex items-center gap-2 rounded-lg border p-3">
                                <input type="radio" name="company" value="{{ $c }}" required @checked(old('company', count($companies) === 1 ? $c : null) === $c)> {{ $c }}
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <fieldset>
                    <legend class="font-medium">Type of leave</legend>
                    <div class="mt-1 grid sm:grid-cols-2 gap-2">
                        @foreach ($typeChoices as $key => $label)
                            <label class="flex items-center gap-2 rounded-lg border p-3">
                                <input type="radio" name="type" value="{{ $key }}" x-model="type" required>
                                <span>{{ $label }} @if (in_array($key, $laterTypes, true))<span class="text-xs text-gray-500">(attach document, can be added later)</span>@elseif (in_array($key, $proofTypes, true))<span class="text-xs text-gray-500">(attach document)</span>@endif</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div class="grid sm:grid-cols-2 gap-3">
                    <div><span class="font-medium">Applicant</span><div class="mt-1 rounded-lg bg-gray-50 px-3 py-2">{{ $me->name }}</div></div>
                    <div><span class="font-medium">Date applied</span><div class="mt-1 rounded-lg bg-gray-50 px-3 py-2">{{ today()->uiDate() }}</div></div>
                    <div><span class="font-medium">Position</span><div class="mt-1 rounded-lg bg-gray-50 px-3 py-2">{{ $me->position ?: '-' }}</div></div>
                    <div>
                        <label for="key_holder_id" class="font-medium">Office key holder (keeps the office key while you are away)</label>
                        <select id="key_holder_id" name="key_holder_id" class="{{ $field }}" x-ref="holder">
                            <option value="">None</option>
                            @foreach ($colleagues as $c)
                                <option value="{{ $c->id }}" @selected((string) old('key_holder_id') === (string) $c->id)>{{ $c->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="start_date" class="font-medium">Leave from</label>
                        <input id="start_date" type="date" name="start_date" value="{{ old('start_date', $emergency ? today()->toDateString() : null) }}" class="{{ $field }}" required x-ref="start"
                               @change="if (!$refs.end.value || $refs.end.value < $el.value) $refs.end.value = $el.value; $refs.end.min = $el.value">
                    </div>
                    <div>
                        <label for="end_date" class="font-medium">Leave to</label>
                        <input id="end_date" type="date" name="end_date" value="{{ old('end_date', $emergency ? today()->toDateString() : null) }}" min="{{ old('start_date') }}" class="{{ $field }}" required x-ref="end">
                    </div>
                </div>
                <div class="-mt-2 space-y-1" aria-live="polite">
                    <p class="text-xs text-gray-500" x-show="info === null">No. of days applied is counted for you: working days only, weekends and public holidays are not counted.</p>
                    <template x-if="info">
                        <div class="space-y-1">
                            <p class="font-medium" data-testid="days-preview">No. of days applied: <span x-text="info.days"></span> working day(s)</p>
                            <p x-show="info.days === 0" class="text-red-700">These dates have no working days. Pick other dates.</p>
                            <p x-show="info.short_notice" class="text-amber-700">Less than <span x-text="noticeDays"></span> days' notice for annual leave. You can still send it; HR will see it was short notice.</p>
                            <p x-show="info.not_eligible" class="text-red-700">Annual leave is not part of your entitlement for this year. Choose another type or talk to HR.</p>
                            <p x-show="info.over_balance" class="text-amber-700">This is more than your annual leave balance (<span x-text="info.balance"></span> day(s) left).</p>
                            <p x-show="info.key_holder_away" class="text-amber-700"><span x-text="info.key_holder_away"></span> is also on leave on some of these dates. Choose another key holder?</p>
                        </div>
                    </template>
                </div>

                <div>
                    <label for="note" class="font-medium">Reason</label>
                    <textarea id="note" name="note" rows="2" maxlength="1000" required class="{{ $field }}">{{ old('note') }}</textarea>
                </div>

                <div>
                    {{-- No "capture" attribute: phones then offer Camera or Photos / Files. --}}
                    <label for="proofs" class="font-medium">Document <span x-text="proofTypes.includes(type) ? '(required for this leave type)' : (@js($laterTypes).includes(type) ? '(you can also add it later, from My leave forms below)' : '(optional)')"></span></label>
                    <input id="proofs" type="file" name="proofs[]" multiple :required="proofTypes.includes(type)" accept="image/jpeg,image/png,application/pdf,.jpg,.jpeg,.png,.pdf"
                           class="mt-1 block w-full text-sm file:me-3 file:px-3 file:py-2 file:rounded-lg file:border-0 file:bg-indigo-50 file:text-indigo-700"
                           aria-describedby="proofs-help">
                    <p id="proofs-help" class="mt-1 text-xs text-gray-500">Photo or PDF (JPG, PNG, PDF), up to {{ \App\Models\Leave::MAX_PROOFS }} files, {{ intdiv((int) config('attendance.leave.proof_max_kb'), 1024) }} MB each. Only you and HR can see them.</p>
                    @if ($errors->any())
                        <p class="mt-1 text-xs font-medium text-amber-700">Files are not kept after an error: please attach them again.</p>
                    @endif
                </div>

                <ul class="list-disc ms-5 text-xs text-gray-600 space-y-1">
                    <li>Annual leave dates qualify with {{ config('attendance.leave.notice_days') }} days' notice from the day you send this form to Admin &amp; HR.</li>
                    <li>Email all your office colleagues 1 day before going on leave.</li>
                </ul>

                {{-- The form's right-hand boxes, this year, approved leave only. --}}
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-center">
                    @foreach ([['Annual leave entitlement', $balance['entitlement']], ['Annual leave taken', $balance['taken']],
                               ['Annual leave balance', $balance['balance']], ['Medical leave taken', $balance['medical']]] as [$label, $value])
                        <div class="rounded-lg border p-2"><div class="text-lg font-semibold">{{ $value ?? '-' }}</div><div class="text-xs text-gray-500">{{ $label }}</div></div>
                    @endforeach
                </div>
                @if (! ($balance['eligible'] ?? true))
                    <p class="text-xs text-gray-600 -mt-2" data-testid="no-entitlement">Annual leave is not part of your entitlement for {{ $balance['year'] }}. You can still send other leave types; talk to HR if this is wrong.</p>
                @elseif ($balance['entitlement'] === null)
                    <p class="text-xs text-gray-500 -mt-2">Your entitlement is not set yet: HR adds it on your employee record.</p>
                @elseif ($balance['carried'] ?? 0)
                    <p class="text-xs text-gray-500 -mt-2">Balance includes {{ $balance['carried'] }} day(s) brought forward from {{ $balance['year'] - 1 }}.</p>
                @endif

                <x-signature-pad name="signature" label="Signature of applicant" />

                <button class="w-full py-3 bg-indigo-600 text-white rounded-lg font-semibold">Send leave form to HR</button>
            </form>

            <h3 class="font-semibold text-gray-800" id="my-forms">My leave forms ({{ $leaves->total() }})</h3>
            <div class="bg-white shadow rounded-2xl divide-y text-sm">
                @forelse ($leaves as $leave)
                    <div class="p-4 flex flex-wrap items-center gap-3">
                        <span class="font-medium">{{ $typeLabels[$leave->type] ?? ucfirst($leave->type) }}</span>
                        <span>{{ $leave->start_date->uiDate() }} &ndash; {{ $leave->end_date->uiDate() }}</span>
                        @if ($leave->days !== null) <span class="text-gray-500">{{ $leave->days }} working day(s)</span> @endif
                        <x-status-badge :status="$leave->status" />
                        <a href="{{ route('leaves.form', $leave) }}" class="text-xs text-indigo-700 underline">View / print form</a>
                        <a href="{{ route('leaves.form.pdf', [$leave, 'download' => 1]) }}" class="text-xs text-indigo-700 underline">Download PDF</a>
                        @if ($leave->decision_reason)
                            <span class="basis-full text-gray-600">HR: {{ $leave->decision_reason }}</span>
                        @endif
                        @foreach ($leave->attachments ?? [] as $i => $file)
                            <a href="{{ route('leaves.proof', [$leave, $i]) }}" target="_blank" rel="noopener" class="text-xs text-indigo-700 underline">{{ $file['name'] }}</a>
                        @endforeach
                        @if ($leave->missingProof())
                            <span class="badge bg-amber-50 text-amber-800 ring-amber-600/30">No document yet</span>
                        @endif
                        @if (in_array($leave->status, ['pending', 'approved'], true) && count($leave->attachments ?? []) < \App\Models\Leave::MAX_PROOFS)
                            {{-- e.g. the MC after sick leave was sent; HR and Super Admin see it on Leave records. --}}
                            <form method="POST" action="{{ route('leaves.proofs', $leave) }}" enctype="multipart/form-data" class="basis-full flex flex-wrap items-center gap-2">
                                @csrf
                                <label for="add-proof-{{ $leave->id }}" class="text-xs text-gray-600">Add document (JPG, PNG, PDF):</label>
                                <input id="add-proof-{{ $leave->id }}" type="file" name="proofs[]" multiple required accept="image/jpeg,image/png,application/pdf,.jpg,.jpeg,.png,.pdf"
                                       class="text-xs file:me-2 file:px-2 file:py-1 file:rounded-lg file:border-0 file:bg-indigo-50 file:text-indigo-700">
                                <button class="px-3 py-1 rounded-lg bg-indigo-600 text-white text-xs">Add document</button>
                            </form>
                        @endif
                        @if ($leave->status === 'pending')
                            <form method="POST" action="{{ route('leaves.cancel', $leave) }}" class="ml-auto" data-confirm="Withdraw this leave request?">
                                @csrf
                                <button class="text-red-600 underline">Withdraw</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <div class="p-6 text-center text-gray-500">No leave yet.</div>
                @endforelse
            </div>

            {{ $leaves->links() }}
        </div>
    </div>

    <script nonce="{{ Vite::cspNonce() }}">
        // My leave form: live days / notice / balance / key holder check (server-side, same rules as sending).
        function leavePreview(type, proofTypes, url, noticeDays) {
            return {
                type, proofTypes, noticeDays, info: null, seq: 0,
                init() { this.check(); },
                async check() {
                    const start = this.$refs.start.value, end = this.$refs.end.value;
                    if (!start || !end || end < start) { this.info = null; return; }
                    const n = ++this.seq;
                    const q = new URLSearchParams({ start_date: start, end_date: end, type: this.type, key_holder_id: this.$refs.holder.value });
                    try {
                        const r = await fetch(url + '?' + q, { headers: { Accept: 'application/json' } });
                        if (n === this.seq) this.info = r.ok ? await r.json() : null;
                    } catch (e) { if (n === this.seq) this.info = null; }
                },
            };
        }
    </script>
</x-app-layout>
