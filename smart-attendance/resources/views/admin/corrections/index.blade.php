<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Corrections</h2>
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

            <h3 class="font-semibold">Waiting requests ({{ $pending->total() }})</h3>
            @forelse ($pending as $c)
                <article class="bg-white shadow rounded-xl p-4 text-sm space-y-2">
                    <div class="flex flex-wrap gap-3 items-center">
                        <span class="font-semibold">{{ $c->user->name }}</span>
                        <span class="text-gray-500">{{ $c->user->department?->name }}</span>
                        <span>{{ $c->work_date->format('D d M Y') }}:
                            @if ($c->isAppeal())
                                <span class="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-800 text-xs">Appeal</span>
                                accept the {{ $c->record?->type === 'out' ? 'check-out' : 'check-in' }} at <strong>{{ $c->record?->server_time?->format('H:i') }}</strong>
                                ({{ str_replace('_', ' ', (string) $c->record?->attempt?->final_result) }})
                            @endif
                            @isset($c->requested_change['check_in']) in <strong>{{ $c->requested_change['check_in'] }}</strong> @endisset
                            @isset($c->requested_change['check_out']) out <strong>{{ $c->requested_change['check_out'] }}</strong> @endisset
                        </span>
                        <span class="ml-auto text-xs text-gray-500">sent {{ $c->created_at->diffForHumans() }}</span>
                    </div>
                    <div class="text-gray-700">"{{ $c->reason }}"</div>
                    @if ($c->attachment_path)
                        <a href="{{ route('admin.corrections.attachment', $c) }}" class="text-indigo-600 text-xs">Download attachment</a>
                    @endif
                    @if ($c->isAppeal() && $c->record?->attendance_day_id)
                        <div class="flex gap-3 text-xs">
                            <a href="{{ route('admin.days.show', $c->record->attendance_day_id) }}" class="text-indigo-600">Day history</a>
                            @can('view-attendance-photos')
                                <a href="{{ route('admin.days.photos', $c->record->attendance_day_id) }}" class="text-indigo-600">Compare photos</a>
                            @endcan
                        </div>
                    @endif
                    <form method="POST" action="{{ route('admin.corrections.decide', [$c, 'approve']) }}" class="flex flex-wrap gap-2">
                        @csrf
                        <input name="decision_reason" required minlength="3" placeholder="Decision reason (required, sent to the employee)" class="{{ $field }} flex-1" aria-label="Decision reason">
                        <button class="px-3 py-2 rounded-lg bg-green-600 text-white">Approve</button>
                        <button formaction="{{ route('admin.corrections.decide', [$c, 'reject']) }}" class="px-3 py-2 rounded-lg bg-red-600 text-white">Reject</button>
                    </form>
                </article>
            @empty
                <div class="bg-white shadow rounded-xl p-6 text-center text-gray-500 text-sm">No waiting requests.</div>
            @endforelse
            {{ $pending->links() }}

            <form method="POST" action="{{ route('admin.corrections.absence') }}" class="bg-white shadow rounded-xl p-4 space-y-2 text-sm">
                @csrf
                <h3 class="font-semibold">Record an authorised absence</h3>
                <div class="grid sm:grid-cols-3 gap-2">
                    <select name="user_id" class="{{ $field }}" required aria-label="Employee">
                        <option value="">Employee...</option>
                        @foreach ($employees as $e) <option value="{{ $e->id }}">{{ $e->name }} ({{ $e->employee_id }})</option> @endforeach
                    </select>
                    <input type="date" name="work_date" class="{{ $field }}" required aria-label="Date">
                    <input name="reason" required placeholder="Reason (required)" class="{{ $field }}" aria-label="Reason">
                </div>
                <input name="evidence_note" placeholder="Evidence note, e.g. 'Court summons seen by HR'" class="{{ $field }} w-full" aria-label="Evidence note">
                <button class="px-3 py-2 rounded-lg bg-gray-800 text-white">Record</button>
            </form>

            <div class="bg-white shadow rounded-xl p-4 text-sm">
                <h3 class="font-semibold mb-2">Recently decided</h3>
                @foreach ($decided as $c)
                    <div class="py-1">{{ $c->user->name }} &middot; {{ $c->work_date->format('d M') }} &middot; {{ $c->status }} by {{ $c->decider?->name }}: {{ $c->decision_reason }}</div>
                @endforeach
            </div>
        </div>
    </div>
</x-app-layout>
