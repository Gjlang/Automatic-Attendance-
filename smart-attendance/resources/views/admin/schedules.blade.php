<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Work schedules</h2>
    </x-slot>

    @php
        $days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $field = 'rounded-lg border-gray-300 text-sm';
    @endphp

    <div class="py-6">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('admin._people-tabs')
            <x-flash />

            @forelse ($schedules as $s)
                <form method="POST" action="{{ route('admin.schedules.update', $s) }}" class="bg-white shadow rounded-xl p-4 space-y-3">
                    @csrf @method('PUT')
                    <div class="grid sm:grid-cols-4 gap-3">
                        <input name="name" aria-label="Schedule name" value="{{ $s->name }}" class="{{ $field }}" required>
                        <input type="time" name="start_time" aria-label="Start time" value="{{ substr($s->start_time, 0, 5) }}" class="{{ $field }}" required>
                        <input type="time" name="end_time" aria-label="End time" value="{{ substr($s->end_time, 0, 5) }}" class="{{ $field }}" required>
                        <input type="number" name="grace_minutes" aria-label="Grace minutes" value="{{ $s->grace_minutes }}" min="0" class="{{ $field }}" title="Grace minutes" required>
                    </div>
                    <div class="flex flex-wrap items-center gap-4 text-sm">
                        @foreach ($days as $n => $label)
                            <label class="flex items-center gap-1">
                                <input type="checkbox" name="working_days[]" value="{{ $n }}" @checked(in_array($n, $s->working_days ?? []))> {{ $label }}
                            </label>
                        @endforeach
                        <label class="flex items-center gap-1 ml-auto">
                            <input type="checkbox" name="is_default" value="1" @checked($s->is_default)> Default
                        </label>
                        <input name="reason" aria-label="Reason for change" placeholder="Reason for change" class="{{ $field }}">
                        <button class="px-3 py-2 bg-gray-800 text-white rounded-lg">Save</button>
                    </div>
                </form>
            @empty
                <p class="empty-state bg-white shadow rounded-xl">No work schedules yet. Add one below, then assign it to employees.</p>
            @endforelse

            <form method="POST" action="{{ route('admin.schedules.store') }}" class="bg-white shadow rounded-xl p-4 space-y-3 border-2 border-dashed">
                @csrf
                <div class="font-medium text-sm">Add a schedule</div>
                <div class="grid sm:grid-cols-4 gap-3">
                    <input name="name" aria-label="New schedule name" placeholder="Name" class="{{ $field }}" required>
                    <input type="time" name="start_time" aria-label="Start time" value="09:00" class="{{ $field }}" required>
                    <input type="time" name="end_time" aria-label="End time" value="18:00" class="{{ $field }}" required>
                    <input type="number" name="grace_minutes" aria-label="Grace minutes" value="10" min="0" class="{{ $field }}" required>
                </div>
                <div class="flex flex-wrap items-center gap-4 text-sm">
                    @foreach ($days as $n => $label)
                        <label class="flex items-center gap-1">
                            <input type="checkbox" name="working_days[]" value="{{ $n }}" @checked($n <= 5)> {{ $label }}
                        </label>
                    @endforeach
                    <button class="ml-auto px-3 py-2 bg-indigo-600 text-white rounded-lg">Add</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
