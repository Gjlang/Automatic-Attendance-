<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Review queue</h2>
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

            <form method="GET" class="flex gap-2 text-sm">
                <select name="status" class="{{ $field }}" aria-label="Filter by status">
                    <option value="">All waiting records ({{ $records->total() }})</option>
                    @foreach (['rejected', 'pending_verification', 'present_on_time', 'present_late', 'checked_out', 'early_departure'] as $s)
                        <option value="{{ $s }}" @selected(request('status') === $s)>{{ str_replace('_', ' ', $s) }}</option>
                    @endforeach
                </select>
                <button class="px-3 py-2 bg-gray-800 text-white rounded-lg">Filter</button>
            </form>

            @if ($records->isNotEmpty())
                {{-- Bulk decision: tick records below (they point at this form with form="bulk-form"). --}}
                <form id="bulk-form" method="POST" action="{{ route('admin.review.bulk') }}"
                    class="bg-white shadow rounded-xl p-4 text-sm space-y-2 sticky top-0 z-10"
                    x-data="{ count: 0, all: false,
                        sync() { this.count = document.querySelectorAll('input[form=bulk-form][name=\'ids[]\']:checked').length },
                        toggle() { document.querySelectorAll('input[form=bulk-form][name=\'ids[]\']').forEach(c => c.checked = this.all); this.sync() } }"
                    @change.window="sync()">
                    @csrf
                    <div class="flex flex-wrap items-center gap-3">
                        <label class="flex items-center gap-2 font-medium">
                            <input type="checkbox" x-model="all" @change="toggle()" class="rounded border-gray-300"> Select all on this page
                        </label>
                        <span class="text-gray-500"><span x-text="count">0</span> selected</span>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <input name="comment" required minlength="3" placeholder="One comment for all selected (required, saved in the audit log)" class="{{ $field }} flex-1" aria-label="Comment for selected records">
                        <button name="decision" value="approve" :disabled="count === 0" class="px-3 py-2 rounded-lg bg-green-600 text-white disabled:opacity-50">Approve selected</button>
                        <button name="decision" value="reject" :disabled="count === 0" class="px-3 py-2 rounded-lg bg-red-600 text-white disabled:opacity-50">Reject selected</button>
                        <button name="decision" value="retake" :disabled="count === 0" class="px-3 py-2 rounded-lg bg-gray-600 text-white disabled:opacity-50">Retake selected</button>
                    </div>
                </form>
            @endif

            @forelse ($records as $r)
                @php($a = $r->attempt)
                @php($hours = (int) $r->server_time->diffInHours(now(), true))
                <article class="bg-white shadow rounded-xl p-4 text-sm space-y-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <input type="checkbox" name="ids[]" value="{{ $r->id }}" form="bulk-form" class="rounded border-gray-300"
                            aria-label="Select {{ $r->user->name }} {{ $r->server_time->format('d M H:i') }}">
                        <a href="{{ route('admin.employees.attendance', $r->user_id) }}" class="font-semibold text-indigo-700">{{ $r->user->name }}</a>
                        <span class="text-gray-500">{{ $r->user->department?->name }}</span>
                        <span>{{ $r->type === 'in' ? 'Check-in' : 'Check-out' }} {{ $r->server_time->format('D d M H:i') }}</span>
                        <span class="px-2 py-0.5 rounded-full text-xs {{ $r->status === 'rejected' ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-800' }}">{{ str_replace('_', ' ', $r->status) }}</span>
                        <span class="ml-auto text-xs {{ $hours >= 24 ? 'text-red-700 font-semibold' : 'text-gray-500' }}">waiting {{ $r->server_time->diffForHumans(now(), true) }}</span>
                    </div>
                    <div class="text-gray-700">{{ $r->review_reason }}</div>
                    @if ($a)
                        <div class="grid sm:grid-cols-4 gap-2 text-xs bg-gray-50 rounded-lg p-2">
                            <div>GPS: {{ $a->location_result }}<br>{{ $a->distance_m !== null ? round($a->distance_m, 1).' m' : '–' }} away, &plusmn;{{ $a->accuracy_m !== null ? round($a->accuracy_m) : '–' }} m{{ $a->location_borderline ? ', borderline' : '' }}
                                @if ($a->gps_flags) <br>flags: {{ implode(', ', $a->gps_flags) }} @endif</div>
                            <div>Face: {{ $a->face_result ?? '–' }}<br>score {{ $a->face_score ?? '–' }}</div>
                            <div>Liveness: {{ $a->liveness_result ?? '–' }}<br>score {{ $a->liveness_score ?? '–' }}</div>
                            <div>Device: {{ ($a->flags['new_device'] ?? false) ? 'new device' : 'trusted' }}
                                @if ($photoUrls[$r->id]) <br><a href="{{ route('admin.days.photos', $r->attendance_day_id) }}" class="inline-block mt-1 px-2 py-1 rounded-md bg-indigo-600 text-white text-xs font-semibold whitespace-nowrap">Check photo</a> @endif</div>
                        </div>
                    @endif
                    <form method="POST" action="{{ route('admin.review.decide', [$r, 'approve']) }}" class="flex flex-wrap gap-2">
                        @csrf
                        <input name="comment" required minlength="3" placeholder="Comment (required, saved in the audit log)" class="{{ $field }} flex-1" aria-label="Review comment">
                        <button type="submit" class="px-3 py-2 rounded-lg bg-green-600 text-white">Approve</button>
                        <button type="submit" formaction="{{ route('admin.review.decide', [$r, 'reject']) }}" class="px-3 py-2 rounded-lg bg-red-600 text-white">Reject</button>
                        <button type="submit" formaction="{{ route('admin.review.decide', [$r, 'retake']) }}" class="px-3 py-2 rounded-lg bg-gray-600 text-white">Request retake</button>
                    </form>
                </article>
            @empty
                <div class="bg-white shadow rounded-xl p-6 text-center text-gray-500">Nothing waiting for review.</div>
            @endforelse

            {{ $records->links() }}
        </div>
    </div>
</x-app-layout>
