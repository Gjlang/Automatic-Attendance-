<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $day->user->name }} &middot; {{ $day->work_date->format('D d M Y') }}</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <section class="bg-white shadow rounded-xl p-4 text-sm">
                <div>Status: <strong>{{ str_replace('_', ' ', $day->day_status) }}</strong> &middot; record {{ $day->status }}
                    &middot; in {{ $day->opened_at?->format('H:i') ?? '–' }} &middot; out {{ $day->closed_at?->format('H:i') ?? '–' }}
                    @if ($day->total_minutes !== null) &middot; {{ intdiv($day->total_minutes, 60) }}h {{ $day->total_minutes % 60 }}m @endif</div>
                @if ($day->note) <div class="text-gray-600">Note: {{ $day->note }}</div> @endif
            </section>

            <section class="bg-white shadow rounded-xl p-4 text-sm overflow-x-auto">
                <h3 class="font-semibold mb-2">All records of this day (nothing is ever deleted)</h3>
                <table class="min-w-full">
                    <thead class="text-left text-gray-500"><tr><th>Type</th><th>Time</th><th>Status</th><th>Original</th><th>Source</th><th>Review</th><th>Superseded</th></tr></thead>
                    <tbody class="divide-y">
                        @foreach ($day->records->sortBy('id') as $r)
                            <tr class="{{ $r->superseded_at ? 'text-gray-400' : '' }}">
                                <td class="py-1">{{ $r->type }}</td><td>{{ $r->server_time->format('d M H:i') }}</td><td>{{ $r->status }}</td>
                                <td>{{ $r->original_status }}</td><td>{{ $r->source }}{{ $r->correction_request_id ? ' (#'.$r->correction_request_id.')' : '' }}</td>
                                <td>{{ $r->review_decision }} {{ $r->reviewer?->name }}</td><td>{{ $r->superseded_at?->format('d M H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>

            <form method="POST" action="{{ route('admin.days.correct', $day) }}" class="bg-white shadow rounded-xl p-4 text-sm space-y-2">
                @csrf
                <h3 class="font-semibold">Correct this day</h3>
                <div class="grid sm:grid-cols-4 gap-2">
                    <label>Check-in <input type="time" name="check_in" class="{{ $field }} w-full"></label>
                    <label>Check-out <input type="time" name="check_out" class="{{ $field }} w-full"></label>
                    <label class="sm:col-span-2">Reason (required) <input name="reason" required class="{{ $field }} w-full"></label>
                </div>
                <button class="px-3 py-2 rounded-lg bg-indigo-600 text-white">Save correction</button>
                <p class="text-xs text-gray-500">Adds new records marked "manual_correction"; the old ones stay visible above.</p>
            </form>

            <section class="bg-white shadow rounded-xl p-4 text-sm">
                <h3 class="font-semibold mb-2">Change history</h3>
                @forelse ($history as $h)
                    <div class="py-2 border-b last:border-0">
                        <div><strong>{{ $h->actor?->name ?? 'System' }}</strong> &middot; {{ $h->created_at->format('d M Y H:i') }} &middot; <span class="font-mono text-xs">{{ $h->action }}</span></div>
                        @if ($h->reason) <div class="text-gray-700">Why: {{ $h->reason }}</div> @endif
                        <div class="text-xs text-gray-500">Old: {{ json_encode($h->old_values) }} &rarr; New: {{ json_encode($h->new_values) }}</div>
                    </div>
                @empty
                    <div class="text-gray-500">No manual changes.</div>
                @endforelse
            </section>
        </div>
    </div>
</x-app-layout>
