<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">My leave</h2>
    </x-slot>

    @php
        $field = 'mt-1 block w-full rounded-lg border-gray-300 text-sm';
        $badge = ['pending' => 'bg-amber-100 text-amber-800', 'approved' => 'bg-green-100 text-green-800',
                  'rejected' => 'bg-red-100 text-red-800', 'cancelled' => 'bg-gray-200 text-gray-700'];
    @endphp

    <div class="py-6">
        <div class="max-w-xl mx-auto px-4 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm" role="status">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm" role="alert">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('leaves.store') }}" enctype="multipart/form-data" class="bg-white shadow rounded-2xl p-5 space-y-3 text-sm">
                @csrf
                <p class="text-gray-600">Ask for leave. HR approves or rejects it; approved leave is never counted as absent.</p>
                <div>
                    <label for="type" class="font-medium">Type</label>
                    <select id="type" name="type" class="{{ $field }}" required>
                        @foreach ($typeChoices as $key => $label)
                            <option value="{{ $key }}" @selected(old('type') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="start_date" class="font-medium">From</label>
                        <input id="start_date" type="date" name="start_date" value="{{ old('start_date') }}" class="{{ $field }}" required>
                    </div>
                    <div>
                        <label for="end_date" class="font-medium">To</label>
                        <input id="end_date" type="date" name="end_date" value="{{ old('end_date') }}" class="{{ $field }}" required>
                    </div>
                </div>
                <div>
                    <label for="note" class="font-medium">Reason</label>
                    <textarea id="note" name="note" rows="2" maxlength="1000" required class="{{ $field }}">{{ old('note') }}</textarea>
                </div>
                <div>
                    {{-- No "capture" attribute: phones then offer Camera or Photos / Files. --}}
                    <label for="proofs" class="font-medium">Proof (required)</label>
                    <input id="proofs" type="file" name="proofs[]" multiple required accept="image/jpeg,image/png,application/pdf,.jpg,.jpeg,.png,.pdf"
                           class="mt-1 block w-full text-sm file:me-3 file:px-3 file:py-2 file:rounded-lg file:border-0 file:bg-indigo-50 file:text-indigo-700"
                           aria-describedby="proofs-help">
                    <p id="proofs-help" class="mt-1 text-xs text-gray-500">Photo or PDF (JPG, PNG, PDF), up to {{ \App\Models\Leave::MAX_PROOFS }} files, 5 MB each. Only you and HR can see them.</p>
                </div>
                <button class="w-full py-2 bg-indigo-600 text-white rounded-lg">Request leave</button>
            </form>

            <div class="bg-white shadow rounded-2xl divide-y text-sm">
                @forelse ($leaves as $leave)
                    <div class="p-4 flex flex-wrap items-center gap-3">
                        <span class="font-medium">{{ $typeLabels[$leave->type] ?? ucfirst($leave->type) }}</span>
                        <span>{{ $leave->start_date->format('d M Y') }} &ndash; {{ $leave->end_date->format('d M Y') }}</span>
                        <span class="px-2 py-1 rounded-full text-xs {{ $badge[$leave->status] ?? '' }}">{{ $leave->status }}</span>
                        @if ($leave->decision_reason)
                            <span class="basis-full text-gray-600">HR: {{ $leave->decision_reason }}</span>
                        @endif
                        @foreach ($leave->attachments ?? [] as $i => $file)
                            <a href="{{ route('leaves.proof', [$leave, $i]) }}" target="_blank" rel="noopener" class="text-xs text-indigo-700 underline">{{ $file['name'] }}</a>
                        @endforeach
                        @if ($leave->status === 'pending')
                            <form method="POST" action="{{ route('leaves.cancel', $leave) }}" class="ml-auto">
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
</x-app-layout>
