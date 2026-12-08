<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Correction requests</h2>
    </x-slot>

    @php
        $field = 'mt-1 block w-full rounded-lg border-gray-300 text-sm';
        $badge = ['pending' => 'bg-amber-100 text-amber-800', 'approved' => 'bg-green-100 text-green-800', 'rejected' => 'bg-red-100 text-red-800'];
    @endphp

    <div class="py-6">
        <div class="max-w-xl mx-auto px-4 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm" role="status">{{ session('status') }}</div>
            @endif

            <form method="POST" action="{{ route('corrections.store') }}" enctype="multipart/form-data" class="bg-white shadow rounded-2xl p-5 space-y-3 text-sm">
                @csrf
                <p class="text-gray-600">Forgot to scan, or the time is wrong? Ask HR to correct it. HR sees your reason and decides.</p>
                <div>
                    <label for="work_date" class="font-medium">Date</label>
                    <input id="work_date" type="date" name="work_date" value="{{ old('work_date', $date) }}" max="{{ today()->toDateString() }}" class="{{ $field }}" required>
                    <x-input-error :messages="$errors->get('work_date')" />
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="check_in" class="font-medium">Check-in time</label>
                        <input id="check_in" type="time" name="check_in" value="{{ old('check_in') }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label for="check_out" class="font-medium">Check-out time</label>
                        <input id="check_out" type="time" name="check_out" value="{{ old('check_out') }}" class="{{ $field }}">
                    </div>
                </div>
                <x-input-error :messages="$errors->get('check_in')" />
                <div>
                    <label for="reason" class="font-medium">Reason</label>
                    <textarea id="reason" name="reason" rows="3" class="{{ $field }}" required>{{ old('reason') }}</textarea>
                    <x-input-error :messages="$errors->get('reason')" />
                </div>
                <div>
                    <label for="attachment" class="font-medium">Attachment (optional: PDF, JPG or PNG, max {{ (int) (config('attendance.corrections.attachment_max_kb') / 1024) }} MB)</label>
                    <input id="attachment" type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png" class="mt-1 block w-full">
                    <x-input-error :messages="$errors->get('attachment')" />
                </div>
                <button class="w-full py-3 rounded-xl bg-indigo-600 text-white font-semibold">Send to HR</button>
            </form>

            <div class="bg-white shadow rounded-2xl divide-y text-sm">
                @forelse ($requests as $r)
                    <div class="p-4 space-y-1">
                        <div class="flex flex-wrap gap-2 items-center">
                            <span class="font-medium">{{ $r->work_date->format('D d M Y') }}</span>
                            <span class="text-gray-500">
                                @if ($r->isAppeal()) appeal of {{ $r->record?->type === 'out' ? 'check-out' : 'check-in' }} {{ $r->record?->server_time?->format('H:i') }} @endif
                                @isset($r->requested_change['check_in']) in {{ $r->requested_change['check_in'] }} @endisset
                                @isset($r->requested_change['check_out']) out {{ $r->requested_change['check_out'] }} @endisset
                            </span>
                            <span class="ml-auto px-2 py-0.5 rounded-full text-xs {{ $badge[$r->status] ?? '' }}">{{ $r->status }}</span>
                        </div>
                        @if ($r->decision_reason) <div class="text-gray-600">HR: {{ $r->decision_reason }}</div> @endif
                    </div>
                @empty
                    <div class="p-4 text-gray-500">No requests yet.</div>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
