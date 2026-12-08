{{--
    Several days like the month Excel: one row per person, a column per day (in above out), counts on the right.
    Status stays visible on screen: the cell colour + word (Late in red, Absent, Leave, ...), hours under the times,
    and the full status in the cell's tooltip. Variables come from index.blade.php ($grid, $hm, $from, $to).
--}}
@php
    $today = today()->toDateString();
    $tone = [ // cell background per status
        'late' => 'bg-red-50', 'absent' => 'bg-red-100', 'pending_review' => 'bg-purple-100', 'missing_checkout' => 'bg-orange-50',
        'on_leave' => 'bg-sky-100', 'authorized_absence' => 'bg-sky-100', 'holiday' => 'bg-violet-100', 'off' => 'bg-gray-200',
    ];
    $word = [ // shown when there is no check-in time
        'absent' => ['Absent', 'text-red-800 font-semibold'], 'not_checked_in' => ['Not in', 'text-gray-500'],
        'pending_review' => ['Pending', 'text-purple-800 font-semibold'], 'on_leave' => ['Leave', 'text-sky-800 font-semibold'],
        'authorized_absence' => ['Leave', 'text-sky-800 font-semibold'], 'holiday' => ['Holiday', 'text-violet-800 font-semibold'],
        'off' => ['Off', 'text-gray-500'],
    ];
    $label = fn ($s) => ucfirst(str_replace('_', ' ', $s));
    $employees = $grid['employees'];
@endphp

<div class="bg-white shadow rounded-xl overflow-auto max-h-[calc(100vh-5rem)]" tabindex="0" aria-label="Attendance grid, scrolls sideways">
    <table class="min-w-full border-collapse text-base">
        <caption class="sr-only">Attendance {{ $from->toDateString() }} to {{ $to->toDateString() }}, one row per employee</caption>
        <thead class="sticky top-0 z-20 text-white">
            <tr>
                <th scope="col" class="sticky left-0 z-30 bg-indigo-800 border border-indigo-900 px-3 py-2 text-left min-w-[13rem]">Employee</th>
                @foreach ($grid['dates'] as $d)
                    <th scope="col" class="border border-indigo-900 px-2 py-1 text-center min-w-[5rem] {{ $d->isWeekend() ? 'bg-gray-500' : 'bg-indigo-800' }}">
                        <time datetime="{{ $d->toDateString() }}">{{ $d->format('j M') }}<span class="block text-sm font-normal">{{ $d->format('D') }}</span></time>
                    </th>
                @endforeach
                @foreach (['Present', 'Late', 'Absent', 'Leave', 'Hours'] as $h)
                    <th scope="col" class="border border-amber-500 bg-amber-500 px-2 py-2 text-center text-gray-900">{{ $h }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($employees as $e)
                <tr class="{{ $loop->even ? 'bg-indigo-50' : 'bg-white' }}">
                    <th scope="row" class="sticky left-0 z-10 bg-inherit border border-gray-300 px-3 py-2 text-left font-normal">
                        <a class="font-semibold text-indigo-700" href="{{ route('admin.employees.attendance', $e['user_id']) }}">{{ $e['name'] }}</a>
                        <div class="text-sm text-gray-500">{{ $e['employee_id'] }}{{ $e['department'] ? ' · '.$e['department'] : '' }}</div>
                    </th>
                    @foreach ($grid['dates'] as $d)
                        @php
                            $date = $d->toDateString();
                            $c = $e['cells'][$date] ?? null;
                            $future = $date > $today && ($c['status'] ?? null) === 'not_checked_in';
                            $bg = $c ? ($tone[$c['status']] ?? ($d->isWeekend() ? 'bg-gray-100' : '')) : '';
                        @endphp
                        <td class="border border-gray-300 px-2 py-1 text-center whitespace-nowrap tabular-nums {{ $bg }}"
                            @if ($c && ! $future) title="{{ $d->format('D d M') }}: {{ $label($c['status']) }}{{ $c['minutes'] ? ' · '.$hm($c['minutes']) : '' }}" @endif
                            @if (($c['status'] ?? null) === 'late') data-late="1" @endif>
                            @if (! $c || $future)
                                <span class="sr-only">no data</span>
                            @elseif ($c['in'])
                                <span @class(['block', 'text-red-700 font-bold' => $c['status'] === 'late'])>{{ $c['in'] }}</span>
                                <span class="block">{{ $c['out'] ?? ($c['status'] === 'missing_checkout' ? 'no out' : '–') }}</span>
                                @if ($c['minutes']) <span class="block text-xs text-gray-500">{{ $hm($c['minutes']) }}</span> @endif
                                @if ($c['status'] !== 'present') <span class="sr-only">{{ $label($c['status']) }}</span> @endif
                            @else
                                @php([$w, $cls] = $word[$c['status']] ?? [$label($c['status']), 'text-gray-600'])
                                <span class="text-sm {{ $cls }}">{{ $w }}</span>
                            @endif
                            @if ($c['needs_review'] ?? false) <span class="block text-amber-600 text-sm" title="Needs review">&#9873;<span class="sr-only">Needs review</span></span> @endif
                        </td>
                    @endforeach
                    @foreach (['attended', 'late', 'absent', 'leave'] as $k)
                        <td class="border border-gray-300 bg-amber-50 px-3 py-1 text-center font-semibold tabular-nums">{{ $e['summary'][$k] }}</td>
                    @endforeach
                    <td class="border border-gray-300 bg-amber-50 px-3 py-1 text-center whitespace-nowrap tabular-nums">{{ $hm($e['summary']['minutes']) ?: '0h 0m' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ count($grid['dates']) + 6 }}" class="px-3 py-6 text-center text-gray-500">No employees match these filters.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-600" aria-label="Legend">
    <span><span class="font-bold text-red-700">09:25</span> late</span>
    <span class="inline-flex items-center gap-1"><span class="w-4 h-4 rounded bg-red-100 border"></span> absent</span>
    <span class="inline-flex items-center gap-1"><span class="w-4 h-4 rounded bg-purple-100 border"></span> pending review</span>
    <span class="inline-flex items-center gap-1"><span class="w-4 h-4 rounded bg-sky-100 border"></span> leave</span>
    <span class="inline-flex items-center gap-1"><span class="w-4 h-4 rounded bg-violet-100 border"></span> holiday</span>
    <span class="inline-flex items-center gap-1"><span class="w-4 h-4 rounded bg-gray-200 border"></span> day off / weekend</span>
    <span><span class="text-amber-600">&#9873;</span> needs review</span>
    <span>Top line in, bottom line out. Counts on the right match Reports. Hover a day for its status. Actions (Check photo, Change status) are in the List layout.</span>
</div>
{{ $employees->links() }}
