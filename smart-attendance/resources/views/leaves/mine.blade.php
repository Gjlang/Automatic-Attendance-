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

            <form method="POST" action="{{ route('leaves.store') }}" class="bg-white shadow rounded-2xl p-5 space-y-3 text-sm">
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
                    <label for="note" class="font-medium">Note (optional)</label>
                    <textarea id="note" name="note" rows="2" maxlength="1000" class="{{ $field }}">{{ old('note') }}</textarea>
                </div>
                <button class="w-full py-2 bg-indigo-600 text-white rounded-lg">Request leave</button>
            </form>

            <div class="bg-white shadow rounded-2xl divide-y text-sm">
                @forelse ($leaves as $leave)
                    <div class="p-4 flex flex-wrap items-center gap-3">
                        <span class="font-medium">{{ $typeLabels[$leave->type] ?? ucfirst($leave->type) }}</span>
                        <span>{{ $leave->start_date->format('d M Y') }} &ndash; {{ $leave->end_date->format('d M Y') }}</span>
                        <span class="px-2 py-1 rounded-full text-xs {{ $badge[$leave->status] ?? '' }}">{{ $leave->status }}</span>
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
