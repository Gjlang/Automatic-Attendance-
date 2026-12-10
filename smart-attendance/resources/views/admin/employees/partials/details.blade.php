@php($field = 'rounded-lg border-gray-300 text-sm')

<div class="bg-white shadow rounded-xl p-6 space-y-2 text-sm">
    <div class="font-semibold">Last attendance</div>
    @if ($lastDay)
        <div>
            {{ $lastDay->work_date->uiDay() }}:
            in {{ $lastDay->checkIn?->server_time?->format('H:i') ?? '-' }}
            ({{ $lastDay->checkIn?->status ?? '-' }}),
            out {{ $lastDay->checkOut?->server_time?->format('H:i') ?? '-' }}
            &middot; day status: {{ $lastDay->status }}
        </div>
    @else
        <div class="text-gray-500">No attendance yet.</div>
    @endif
</div>

<div class="bg-white shadow rounded-xl p-6 space-y-3 text-sm">
    <div class="font-semibold">Face registration</div>
    @if ($faceProfile)
        <div>Registered {{ $employee->face_registered_at?->uiDateTime() }} &middot; model {{ $faceProfile->model_version }}</div>
        <form method="POST" action="{{ route('admin.employees.face.reset', $employee) }}" class="flex gap-2"
            data-confirm="Reset this face? The employee must register their face again before the next scan.">
            @csrf
            <input name="reason" placeholder="Reason for reset (required)" class="{{ $field }} flex-1" required aria-label="Reason for face reset">
            <button class="px-3 py-2 bg-red-600 text-white rounded-lg">Reset face</button>
        </form>
        <p class="text-xs text-gray-500">The old registration is kept as "replaced". The employee must register again before the next scan.</p>
    @else
        <div class="text-gray-500">Not registered yet. The employee is asked to register on their next scan.</div>
    @endif

    @if ($faceChecks->isNotEmpty())
        <div class="font-medium pt-2">Recent face checks</div>
        @foreach ($faceChecks as $check)
            <div class="flex flex-wrap gap-3">
                <span class="w-36">{{ $check->created_at->uiDateTime() }}</span>
                <span>{{ $check->match_result }}</span>
                <span class="text-gray-500">score {{ $check->match_score ?? '-' }}</span>
                @if ($photoUrls->has($check->id))
                    <a href="{{ $photoUrls[$check->id] }}" target="_blank" rel="noopener" class="text-indigo-600 ml-auto">View photo</a>
                @endif
            </div>
        @endforeach
    @endif
</div>

<div class="bg-white shadow rounded-xl p-6 space-y-3 text-sm">
    <div class="font-semibold">Trusted devices</div>
    @forelse ($devices as $device)
        <div class="border rounded-lg p-3 space-y-2">
            <div class="flex flex-wrap justify-between gap-2">
                <span class="break-all">{{ $device->label ?: 'Unknown device' }}</span>
                <span class="text-gray-500">
                    first {{ $device->first_seen_at?->uiDate() }}, last {{ $device->last_seen_at?->uiDateTime() }}
                </span>
            </div>
            @if ($device->revoked_at)
                <div class="text-red-700">Revoked {{ $device->revoked_at->uiDateTime() }}</div>
            @else
                <form method="POST" action="{{ route('admin.employees.devices.revoke', [$employee, $device]) }}" class="flex gap-2"
                    data-confirm="Revoke this device? The next scan from it counts as a new device.">
                    @csrf
                    <input name="reason" placeholder="Reason for revoking (required)" class="{{ $field }} flex-1" required aria-label="Reason for revoking">
                    <button class="px-3 py-2 bg-red-600 text-white rounded-lg">Revoke</button>
                </form>
            @endif
        </div>
    @empty
        <div class="text-gray-500">No devices yet. The first phone used for check-in becomes trusted.</div>
    @endforelse
</div>

<div class="bg-white shadow rounded-xl p-6 space-y-3 text-sm">
    <div class="font-semibold">Schedule history</div>
    <p class="text-gray-500">Overrides the work schedule above for the given dates. Adding a new period closes the current open one.</p>
    @foreach ($scheduleHistory as $period)
        <div class="flex justify-between">
            <span>{{ $period->workSchedule->name }}</span>
            <span class="text-gray-500">{{ $period->effective_from->uiDate() }} &ndash; {{ $period->effective_to?->uiDate() ?? 'now' }}</span>
        </div>
    @endforeach
    <form method="POST" action="{{ route('admin.employees.schedules.store', $employee) }}" class="grid sm:grid-cols-2 gap-2">
        @csrf
        <select name="work_schedule_id" class="{{ $field }}" required aria-label="Schedule">
            @foreach ($schedules as $s)
                <option value="{{ $s->id }}">{{ $s->name }} ({{ substr($s->start_time, 0, 5) }}-{{ substr($s->end_time, 0, 5) }})</option>
            @endforeach
        </select>
        <input name="reason" placeholder="Reason (required)" class="{{ $field }}" required aria-label="Reason">
        <label class="flex items-center gap-2">From <input type="date" name="effective_from" class="{{ $field }} flex-1" required></label>
        <label class="flex items-center gap-2">To <input type="date" name="effective_to" class="{{ $field }} flex-1"></label>
        <button class="sm:col-span-2 px-3 py-2 bg-gray-800 text-white rounded-lg">Add schedule period</button>
    </form>
</div>
