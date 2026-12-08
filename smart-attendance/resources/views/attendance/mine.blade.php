<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">My attendance &middot; {{ $month->format('F Y') }}</h2>
            <div class="flex gap-3 text-sm">
                <a class="text-indigo-600" href="?month={{ $month->copy()->subMonth()->format('Y-m') }}">&larr; Previous</a>
                @if ($month->lt(today()->startOfMonth()))
                    <a class="text-indigo-600" href="?month={{ $month->copy()->addMonth()->format('Y-m') }}">Next &rarr;</a>
                @endif
            </div>
        </div>
    </x-slot>

    @php
        $style = [
            'present' => ['bg-green-100 text-green-800', 'Present'],
            'late' => ['bg-red-600 text-white', 'Late'],
            'absent' => ['bg-red-100 text-red-800', 'Absent'],
            'on_leave' => ['bg-sky-100 text-sky-800', 'Leave'],
            'holiday' => ['bg-purple-100 text-purple-800', 'Holiday'],
            'missing_checkout' => ['bg-orange-100 text-orange-800', 'No check-out'],
            'pending_review' => ['bg-gray-200 text-gray-800', 'Pending'],
        ];
        $hm = fn ($m) => intdiv((int) $m, 60).'h '.((int) $m % 60).'m';
    @endphp

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm" role="status">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm" role="alert">{{ $errors->first() }}</div>
            @endif
            <div class="grid grid-cols-3 sm:grid-cols-6 gap-2 text-center text-sm">
                @foreach (['present', 'late', 'absent', 'on_leave', 'holiday'] as $k)
                    <div class="rounded-xl p-3 {{ $style[$k][0] }}">
                        <div class="text-2xl font-semibold">{{ $totals[$k] }}</div>
                        <div>{{ $style[$k][1] }}</div>
                    </div>
                @endforeach
                <div class="rounded-xl p-3 bg-white shadow">
                    <div class="text-lg font-semibold">{{ $hm($totals['worked_minutes']) }}</div>
                    <div>Worked</div>
                </div>
            </div>

            {{-- Calendar --}}
            <div class="bg-white shadow rounded-2xl p-3">
                <div class="grid grid-cols-7 text-center text-xs text-gray-500 mb-1">
                    @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $d) <div>{{ $d }}</div> @endforeach
                </div>
                <div class="grid grid-cols-7 gap-1 text-center text-sm">
                    @for ($i = 1; $i < $month->isoWeekday(); $i++) <div></div> @endfor
                    @foreach ($dates as $entry)
                        @php($s = $entry['status'] ? $style[$entry['status']] ?? null : null)
                        <div class="rounded-lg py-2 {{ $s[0] ?? 'text-gray-400' }} {{ $entry['date']->isToday() ? 'ring-2 ring-indigo-500' : '' }}"
                            title="{{ $s[1] ?? '' }}">
                            <div>{{ $entry['date']->day }}</div>
                            <div class="text-[10px] leading-tight">{{ $s[1] ?? '' }}</div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Day list --}}
            <div class="bg-white shadow rounded-2xl divide-y text-sm">
                @php($listed = collect($dates)->filter(fn ($e) => $e['day'] || $e['status'])->reverse())
                @forelse ($listed as $entry)
                    <div class="px-4 py-3 flex flex-wrap items-center gap-3">
                        <span class="w-28 font-medium">{{ $entry['date']->format('D d M') }}</span>
                        @if ($entry['status'])
                            <span class="px-2 py-0.5 rounded-full text-xs {{ $style[$entry['status']][0] ?? '' }}">{{ $style[$entry['status']][1] ?? $entry['status'] }}</span>
                        @endif
                        @if ($entry['day']?->opened_at)
                            <span>In {{ $entry['day']->opened_at->format('H:i') }}</span>
                            <span>Out {{ $entry['day']->closed_at?->format('H:i') ?? '-' }}</span>
                            @if ($entry['day']->total_minutes !== null)
                                <span class="text-gray-500 ml-auto">{{ $hm($entry['day']->total_minutes) }}
                                    @if ($entry['day']->break_minutes) (break {{ $entry['day']->break_minutes }}m) @endif
                                </span>
                            @endif
                        @endif

                        {{-- Appeals (setting appeals_enabled). Only the scan type, time and result: never scores or photos. --}}
                        @php($dateKey = $entry['date']->toDateString())
                        @if (in_array($dateKey, $pendingDates ?? [], true))
                            <span class="w-full text-xs text-amber-700">Request sent to HR, waiting for a decision.</span>
                        @else
                            @foreach (($appealable ?? collect())->get($dateKey, []) as $scan)
                                <details class="w-full text-xs">
                                    <summary class="cursor-pointer text-indigo-600">
                                        Appeal {{ $scan->type === 'out' ? 'check-out' : 'check-in' }} at {{ $scan->server_time->format('H:i') }}
                                        ({{ str_replace('_', ' ', $scan->attempt->final_result) }})
                                    </summary>
                                    <form method="POST" action="{{ route('corrections.store') }}" class="mt-2 space-y-2">
                                        @csrf
                                        <input type="hidden" name="record_id" value="{{ $scan->id }}">
                                        <label for="appeal-{{ $scan->id }}" class="block font-medium">Why should HR accept this scan?</label>
                                        <textarea id="appeal-{{ $scan->id }}" name="reason" rows="2" minlength="5" maxlength="1000" required class="block w-full rounded-lg border-gray-300 text-sm"></textarea>
                                        <button class="px-3 py-2 rounded-lg bg-indigo-600 text-white">Send appeal to HR</button>
                                    </form>
                                </details>
                            @endforeach
                        @endif
                    </div>
                @empty
                    <div class="px-4 py-6 text-center text-gray-500">No attendance this month.</div>
                @endforelse
            </div>

            <a href="{{ route('attendance.show') }}" class="block text-center text-indigo-600 text-sm">Back to check in / out</a>
        </div>
    </div>
</x-app-layout>
