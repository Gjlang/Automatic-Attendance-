<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Leave calendar</h2>
    </x-slot>

    @php
        $prev = $month->copy()->subMonth()->format('Y-m');
        $next = $month->copy()->addMonth()->format('Y-m');
        $offset = $month->dayOfWeekIso - 1; // Monday first
        $anyone = collect($days)->contains(fn ($l) => $l->isNotEmpty());
    @endphp

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ route('admin.leaves.calendar', ['month' => $prev]) }}" class="px-3 py-2 border rounded-lg text-sm bg-white" aria-label="Previous month">&larr;</a>
                <h3 class="text-lg font-semibold min-w-[10rem] text-center">{{ $month->format('F Y') }}</h3>
                <a href="{{ route('admin.leaves.calendar', ['month' => $next]) }}" class="px-3 py-2 border rounded-lg text-sm bg-white" aria-label="Next month">&rarr;</a>
                <a href="{{ route('admin.leaves.calendar') }}" class="px-3 py-2 border rounded-lg text-sm bg-white">This month</a>
                <a href="{{ route('admin.leaves.index', ['month' => $month->format('Y-m')]) }}" class="ms-auto text-sm text-indigo-700 underline">List view</a>
            </div>
            <p class="text-xs text-gray-500">
                <span class="inline-block w-3 h-3 rounded bg-indigo-600 align-middle"></span> Approved
                <span class="inline-block w-3 h-3 rounded border border-dashed border-amber-500 bg-amber-50 align-middle ms-3"></span> Waiting for a decision
            </p>

            @unless ($anyone)
                <p class="bg-white shadow rounded-xl p-6 text-center text-gray-500">Nobody has approved or pending leave in {{ $month->format('F Y') }}.</p>
            @endunless

            {{-- Desktop / tablet: month grid. --}}
            <div class="hidden sm:grid grid-cols-7 gap-px bg-gray-200 rounded-xl overflow-hidden shadow text-xs">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $w)
                    <div class="bg-gray-50 px-2 py-1 font-medium text-gray-600">{{ $w }}</div>
                @endforeach
                @for ($i = 0; $i < $offset; $i++)
                    <div class="bg-gray-50"></div>
                @endfor
                @foreach ($days as $date => $off)
                    @php($d = \Illuminate\Support\Carbon::parse($date))
                    <div class="bg-white min-h-24 p-1.5 space-y-1 {{ $d->isWeekend() ? 'bg-gray-50' : '' }} {{ $d->isToday() ? 'ring-2 ring-inset ring-indigo-500' : '' }}">
                        <div class="flex justify-between text-gray-500"><span class="font-medium">{{ $d->day }}</span>
                            @if ($holidays->has($date)) <span class="truncate text-red-700" title="{{ $holidays[$date]->name }}">{{ $holidays[$date]->name }}</span> @endif
                        </div>
                        @foreach ($off as $l)
                            <a href="{{ route('leaves.form', $l) }}" title="{{ $l->user->name }}: {{ $typeLabels[$l->type] ?? $l->type }} ({{ $l->status }})"
                               class="block truncate rounded px-1 {{ $l->status === 'approved' ? 'bg-indigo-600 text-white' : 'border border-dashed border-amber-500 bg-amber-50 text-amber-900' }}">{{ $l->user->name }}</a>
                        @endforeach
                    </div>
                @endforeach
            </div>

            {{-- Phone: only the days someone is off. --}}
            <div class="sm:hidden bg-white shadow rounded-xl divide-y text-sm {{ $anyone ? '' : 'hidden' }}">
                @foreach ($days as $date => $off)
                    @continue($off->isEmpty())
                    <div class="p-3">
                        <div class="font-medium">{{ \Illuminate\Support\Carbon::parse($date)->uiDay() }}</div>
                        @foreach ($off as $l)
                            <a href="{{ route('leaves.form', $l) }}" class="flex items-center gap-2 py-0.5">
                                <span class="text-indigo-700 underline">{{ $l->user->name }}</span>
                                <span class="text-gray-500">{{ $typeLabels[$l->type] ?? $l->type }}</span>
                                <x-status-badge :status="$l->status" />
                            </a>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</x-app-layout>
