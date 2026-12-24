<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Past leave forms</h2>
    </x-slot>

    {{-- R27: decided leave that ended over a month ago, one box per employee (open it to see their forms). --}}
    <div class="py-6">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin.leave-board._tabs', ['tab' => 'past'])

            <form method="GET" class="bg-white shadow rounded-xl p-4 flex flex-wrap gap-2">
                <input type="hidden" name="past" value="1">
                <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name or employee ID" class="rounded-lg border-gray-300 text-sm flex-1 min-w-[10rem]" aria-label="Search">
                <button class="px-4 py-2 bg-gray-800 text-white rounded-lg text-sm">Search</button>
                <a href="{{ route('admin.leaves.index', ['past' => 1]) }}" class="px-4 py-2 border rounded-lg text-sm">Reset</a>
            </form>

            @forelse ($groups as $forms)
                @php($user = $forms->first()->user)
                <details class="bg-white shadow rounded-xl text-sm" data-testid="past-employee">
                    <summary class="flex flex-wrap items-center gap-3 p-4 cursor-pointer">
                        <span class="text-base font-semibold text-gray-900">{{ $user->department?->name ?? 'No department' }} - {{ $user->label() }}</span>
                        <span class="ms-auto text-gray-500">{{ $forms->count() }} form(s)</span>
                    </summary>
                    <div class="divide-y border-t">
                        @foreach ($forms as $leave)
                            <div class="px-4 py-3 flex flex-wrap items-center gap-3">
                                <span class="text-indigo-700">{{ $typeLabels[$leave->type] ?? ucfirst($leave->type) }}</span>
                                <span>{{ $leave->start_date->uiDate() }} &ndash; {{ $leave->end_date->uiDate() }}</span>
                                @if ($leave->days !== null) <span class="text-gray-500">{{ $leave->days }} working day(s)</span> @endif
                                <x-status-badge :status="$leave->status" />
                                <a href="{{ route('leaves.form', $leave) }}" class="ms-auto text-indigo-700 underline">Form</a>
                                <a href="{{ route('leaves.form.pdf', [$leave, 'download' => 1]) }}" class="text-indigo-700 underline">PDF</a>
                            </div>
                        @endforeach
                    </div>
                </details>
            @empty
                <div class="bg-white shadow rounded-xl p-6 text-center text-gray-500 text-sm">No past leave forms.</div>
            @endforelse
        </div>
    </div>
</x-app-layout>
