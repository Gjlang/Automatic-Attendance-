<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Attendance dashboard</h2>
            <div class="flex flex-wrap items-center gap-2 text-sm">
                {{-- Export = the table below with the same dates and filters, all rows. (Kept inline on purpose: a short php directive here breaks the php block below.) --}}
                <span class="text-gray-500">Export:</span>
                @foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $fmt => $name)
                    <a href="{{ route('admin.attendance.export', array_filter($filters, fn ($v) => $v !== null && $v !== '') + ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'format' => $fmt]) }}" class="px-3 py-2 bg-white border rounded-lg hover:bg-gray-50">{{ $name }}</a>
                @endforeach
                {{-- Print = the whole chosen month for the people matching the filters on screen (opens a print page). --}}
                <form method="GET" action="{{ route('admin.attendance.print') }}" target="_blank" class="flex flex-wrap items-center gap-2">
                    @foreach ($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                    <input type="hidden" name="autoprint" value="1">
                    <label class="sr-only" for="print-month">Month to print</label>
                    <input id="print-month" type="month" name="month" value="{{ $month->format('Y-m') }}" required class="rounded-lg border-gray-300 text-sm">
                    <button class="px-3 py-2 bg-indigo-600 text-white rounded-lg">Print month</button>
                    <button name="format" value="xlsx" formaction="{{ route('admin.attendance.export-month') }}" formtarget="_self" class="px-3 py-2 bg-white border rounded-lg hover:bg-gray-50">Month Excel</button>
                </form>
                @can('review-attendance')
                    <a href="{{ route('admin.review.index') }}" class="px-3 py-2 bg-amber-500 text-white rounded-lg">Review queue ({{ $overview['pending'] }} pending today)</a>
                @endcan
            </div>
        </div>
    </x-slot>

    @php
        $canPhotos = auth()->user()->can('view-attendance-photos'); // "Check photo" button
        $canReview = auth()->user()->can('review-attendance'); // "Review: in or not?" button
        $canChange = auth()->user()->can('correct-attendance'); // Super Admin + HR: change status
        $field = 'rounded-lg border-gray-300 text-sm';
        $cards = [
            'total' => ['Total employees', null], 'present' => ['Present', 'present'], 'late' => ['Late', 'late'],
            'absent' => ['Absent', 'absent'], 'not_checked_in' => ['Not checked in', 'not_checked_in'],
            'checked_out' => ['Checked out', 'checked_out'], 'pending' => ['Pending verification', 'pending'],
            'on_leave' => ['On leave', 'on_leave'], 'holiday' => ['Holiday', 'holiday'],
        ];
        $badge = [
            'present' => 'bg-green-100 text-green-800', 'late' => 'bg-red-600 text-white', 'absent' => 'bg-red-100 text-red-800',
            'not_checked_in' => 'bg-gray-100 text-gray-700', 'pending_review' => 'bg-purple-100 text-purple-800',
            'on_leave' => 'bg-sky-100 text-sky-800', 'holiday' => 'bg-indigo-100 text-indigo-800', 'off' => 'bg-gray-50 text-gray-500',
            'missing_checkout' => 'bg-orange-100 text-orange-800',
        ];
        $mark = function ($result) {
            if ($result === null || in_array($result, ['not_required', 'not_run'], true)) return ['–', 'text-gray-400', 'not checked'];
            if (in_array($result, ['location_verified', 'face_verified', 'liveness_passed'], true)) return ['✓', 'text-green-600', $result];
            if (str_starts_with($result, 'rejected')) return ['✗', 'text-red-600', $result];
            return ['?', 'text-amber-600', $result];
        };
        $sortLink = fn ($key) => request()->fullUrlWithQuery(['sort' => $key, 'dir' => ($filters['sort'] ?? 'name') === $key && ($filters['dir'] ?? 'asc') === 'asc' ? 'desc' : 'asc', 'page' => null]);
        $hm = fn ($m) => $m === null ? '' : intdiv((int) $m, 60).'h '.((int) $m % 60).'m';
    @endphp

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <x-flash />
            {{-- Overview for today, refreshed every 60 s from a small endpoint --}}
            <section x-data="overviewCards(@js($overview), '{{ route('admin.attendance.overview') }}')" aria-labelledby="today-heading">
                <div class="flex items-baseline justify-between mb-2">
                    <h3 id="today-heading" class="font-semibold">Today &middot; {{ now()->format('D d M Y') }}</h3>
                    <span class="text-xs text-gray-500">Updated <span x-text="data.generated_at.slice(11, 16)"></span></span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
                    @foreach ($cards as $key => [$label, $filter])
                        <a href="{{ $filter ? route('admin.attendance.index', ['status' => $filter]) : route('admin.attendance.index') }}"
                            class="block bg-white shadow rounded-xl p-4 hover:ring-2 hover:ring-indigo-300 {{ ($filters['status'] ?? null) === $filter && $filter ? 'ring-2 ring-indigo-500' : '' }}">
                            <div class="text-2xl font-semibold" x-text="data.{{ $key }}">{{ $overview[$key] }}</div>
                            <div class="text-sm text-gray-600">{{ $label }}</div>
                        </a>
                    @endforeach
                    <div class="bg-indigo-600 text-white shadow rounded-xl p-4">
                        <div class="text-2xl font-semibold"><span x-text="data.attendance_pct ?? '-'">{{ $overview['attendance_pct'] ?? '-' }}</span>%</div>
                        <div class="text-sm opacity-90">Attendance (leave and holidays excluded)</div>
                    </div>
                </div>
            </section>

            {{-- Quick dates: one click, other filters kept --}}
            @php
                $range = fn ($a, $b) => request()->fullUrlWithQuery(['from' => $a->toDateString(), 'to' => $b->toDateString(), 'page' => null]);
                $quick = $presets; // DashboardService::presets(): the same ranges everywhere
                $single = $from->eq($to);
                $deptName = ($filters['department_id'] ?? null) ? $departments->firstWhere('id', $filters['department_id'])?->name : null;
                // Active filters as removable chips (dates only when not the default "today").
                $chips = array_filter([
                    'from' => ! ($single && $from->isToday()) ? ['Dates', $single ? $from->format('d M Y') : $from->format('d M').' – '.$to->format('d M Y')] : null,
                    'q' => ($filters['q'] ?? null) ? ['Search', $filters['q']] : null,
                    'department_id' => $deptName ? ['Department', $deptName] : null,
                    'status' => ($filters['status'] ?? null) ? ['Status', str_replace('_', ' ', $filters['status'])] : null,
                    'verification' => ($filters['verification'] ?? null) ? ['Verification', str_replace('_', ' ', $filters['verification'])] : null,
                    'needs_review' => ! empty($filters['needs_review']) ? ['Needs review', 'yes'] : null,
                ]);
            @endphp
            <nav class="flex flex-wrap items-center gap-2 text-sm" aria-label="Quick date filter">
                @if ($single)
                    <a href="{{ $range($from->copy()->subDay(), $from->copy()->subDay()) }}" class="px-3 py-1.5 bg-white shadow rounded-lg" aria-label="Previous day">&larr;</a>
                    <span class="px-2 font-medium">{{ $from->format('D d M Y') }}</span>
                    <a href="{{ $range($from->copy()->addDay(), $from->copy()->addDay()) }}" class="px-3 py-1.5 bg-white shadow rounded-lg" aria-label="Next day">&rarr;</a>
                @else
                    <span class="px-2 font-medium">{{ $from->format('d M') }} – {{ $to->format('d M Y') }}</span>
                @endif
                @foreach ($quick as $label => [$a, $b])
                    @php($on = $from->eq($a) && $to->eq($b))
                    <a href="{{ $range($a, $b) }}" @class(['px-3 py-1.5 rounded-full border', 'bg-indigo-600 text-white border-indigo-600' => $on, 'bg-white text-gray-700' => ! $on])
                       @if ($on) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </nav>

            {{-- Filters --}}
            <form method="GET" class="bg-white shadow rounded-xl p-4 grid grid-cols-2 md:grid-cols-4 lg:grid-cols-8 gap-2 text-sm">
                <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Name or ID" class="{{ $field }} col-span-2" aria-label="Search name or employee ID">
                <select name="department_id" class="{{ $field }}" aria-label="Department">
                    <option value="">All departments</option>
                    @foreach ($departments as $d)
                        <option value="{{ $d->id }}" @selected(($filters['department_id'] ?? null) == $d->id)>{{ $d->name }}</option>
                    @endforeach
                </select>
                {{-- Picking a date reloads at once (no need to press Filter) --}}
                <label class="flex flex-col"><span class="text-xs text-gray-500">From</span>
                    <input type="date" name="from" value="{{ $from->toDateString() }}" class="{{ $field }}" onchange="if (this.form.to.value < this.value) this.form.to.value = this.value; this.form.requestSubmit()"></label>
                <label class="flex flex-col"><span class="text-xs text-gray-500">To</span>
                    <input type="date" name="to" value="{{ $to->toDateString() }}" class="{{ $field }}" onchange="this.form.requestSubmit()"></label>
                <select name="status" class="{{ $field }}" aria-label="Status">
                    <option value="">Any status</option>
                    @foreach (\App\Services\DashboardService::STATUS_FILTERS as $s)
                        <option value="{{ $s }}" @selected(($filters['status'] ?? null) === $s)>{{ str_replace('_', ' ', $s) }}</option>
                    @endforeach
                </select>
                @if ($showDetails)
                    <select name="verification" class="{{ $field }}" aria-label="Verification result">
                        <option value="">Any verification</option>
                        @foreach (\App\Services\DashboardService::VERIFICATION_FILTERS as $v)
                            <option value="{{ $v }}" @selected(($filters['verification'] ?? null) === $v)>{{ str_replace('_', ' ', $v) }}</option>
                        @endforeach
                    </select>
                @endif
                <label class="flex items-center gap-1"><input type="checkbox" name="needs_review" value="1" @checked(! empty($filters['needs_review']))> Needs review</label>
                <div class="flex gap-2 col-span-2 md:col-span-1">
                    <button class="flex-1 px-3 py-2 bg-gray-800 text-white rounded-lg">Apply</button>
                    <a href="{{ route('admin.attendance.index') }}" class="flex-1 px-3 py-2 border rounded-lg text-center">Reset</a>
                </div>
            </form>

            @if ($chips)
                <div class="flex flex-wrap items-center gap-2 text-sm" aria-label="Active filters">
                    <span class="text-gray-500">Showing:</span>
                    @foreach ($chips as $key => [$label, $value])
                        <a href="{{ request()->fullUrlWithQuery($key === 'from' ? ['from' => null, 'to' => null, 'page' => null] : [$key => null, 'page' => null]) }}"
                           class="inline-flex items-center gap-1 px-2 py-1 rounded-full bg-indigo-50 text-indigo-800 border border-indigo-200"
                           title="Remove this filter">{{ $label }}: {{ $value }} <span aria-hidden="true">&times;</span><span class="sr-only">(remove)</span></a>
                    @endforeach
                </div>
            @endif

            {{-- Table (cards on phones). Today's view refreshes itself every 60 s, so late arrivals turn red without a reload. --}}
            <div id="attendance-table" data-live="{{ $to->isToday() ? '1' : '0' }}">
            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <caption class="sr-only">Employee attendance {{ $from->toDateString() }} to {{ $to->toDateString() }}</caption>
                    <thead class="bg-gray-50 text-left text-gray-500">
                        <tr>
                            <th class="px-3 py-2"><a href="{{ $sortLink('name') }}">Employee</a></th>
                            <th class="px-3 py-2 hidden md:table-cell"><a href="{{ $sortLink('department') }}">Department</a></th>
                            @if ($from->ne($to)) <th class="px-3 py-2"><a href="{{ $sortLink('date') }}">Date</a></th> @endif
                            <th class="px-3 py-2"><a href="{{ $sortLink('check_in') }}">In</a></th>
                            <th class="px-3 py-2"><a href="{{ $sortLink('check_out') }}">Out</a></th>
                            @if ($showDetails)
                                <th class="px-3 py-2 hidden lg:table-cell" title="check-in / check-out">Location</th>
                                <th class="px-3 py-2 hidden lg:table-cell">Face</th>
                                <th class="px-3 py-2 hidden lg:table-cell">Liveness</th>
                            @endif
                            <th class="px-3 py-2"><a href="{{ $sortLink('status') }}">Status</a></th>
                            <th class="px-3 py-2"><span class="sr-only">Review</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($rows as $row)
                            {{-- Late = checked in after start + grace of their schedule (09:10 for 09:00 with 10 min grace) --}}
                            <tr class="{{ $row['status'] === 'late' ? 'bg-red-50 text-red-900 border-l-4 border-red-500' : '' }}"
                                @if ($row['status'] === 'late') data-late="1" @endif>
                                <td class="px-3 py-2">
                                    <a class="font-medium text-indigo-700" href="{{ route('admin.employees.attendance', $row['user_id']) }}">{{ $row['name'] }}</a>
                                    <div class="text-xs text-gray-500">{{ $row['employee_id'] }}</div>
                                </td>
                                <td class="px-3 py-2 hidden md:table-cell">{{ $row['department_name'] }}</td>
                                @if ($from->ne($to)) <td class="px-3 py-2 whitespace-nowrap">{{ $row['date'] }}</td> @endif
                                <td class="px-3 py-2">{{ $row['check_in'] ?? '–' }}</td>
                                <td class="px-3 py-2">{{ $row['check_out'] ?? '–' }} <span class="text-xs text-gray-400">{{ $hm($row['total_minutes']) }}</span></td>
                                @if ($showDetails)
                                    @foreach (['location', 'face', 'liveness'] as $check)
                                        <td class="px-3 py-2 hidden lg:table-cell whitespace-nowrap">
                                            @foreach ($row[$check] as $result)
                                                @php([$sym, $cls, $label] = $mark($result))
                                                <span class="{{ $cls }}" title="{{ $label }}">{{ $sym }}</span><span class="sr-only">{{ $label }}</span>{{ $loop->first ? ' / ' : '' }}
                                            @endforeach
                                        </td>
                                    @endforeach
                                @endif
                                <td class="px-3 py-2">
                                    <span class="px-2 py-0.5 rounded-full text-xs whitespace-nowrap {{ $badge[$row['status']] ?? 'bg-gray-100' }}">{{ str_replace('_', ' ', $row['status']) }}</span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap space-y-1">
                                    @if ($row['needs_review'] && $row['day_id'] && $canReview)
                                        {{-- Opens this person's photos with Approve / Reject for this day --}}
                                        <a href="{{ $canPhotos ? route('admin.days.photos', $row['day_id']) : route('admin.review.index') }}"
                                           class="inline-block px-2 py-1 rounded-md bg-amber-500 text-white text-xs font-semibold">Review: in or not?</a>
                                    @elseif ($row['needs_review'])
                                        <span class="text-amber-600" title="Needs review">&#9873;</span><span class="sr-only">Needs review</span>
                                    @elseif ($row['day_id'] && $canPhotos)
                                        <a href="{{ route('admin.days.photos', $row['day_id']) }}" class="inline-block px-2 py-1 rounded-md bg-indigo-600 text-white text-xs font-semibold">Check photo</a>
                                    @endif
                                    @if ($canChange)
                                        <div x-data="{ open: false }">
                                            <button type="button" @click="open = !open" class="px-2 py-1 rounded-md border text-xs">Change status</button>
                                            {{-- Inline, not a popover: the table box scrolls sideways and would clip it --}}
                                            <form x-show="open" x-cloak data-status-form method="POST" action="{{ route('admin.attendance.status') }}"
                                                  class="mt-1 w-60 bg-gray-50 border rounded-xl p-3 space-y-2 text-left">
                                                @csrf
                                                <input type="hidden" name="user_id" value="{{ $row['user_id'] }}">
                                                <input type="hidden" name="work_date" value="{{ $row['date'] }}">
                                                <div class="text-xs text-gray-500">{{ $row['name'] }} · {{ $row['date'] }}</div>
                                                <select name="status" class="{{ $field }} w-full" aria-label="New status">
                                                    @foreach (\App\Services\CorrectionService::MANUAL_STATUSES as $s)
                                                        <option value="{{ $s }}" @selected($row['status'] === $s)>{{ str_replace('_', ' ', $s) }}</option>
                                                    @endforeach
                                                </select>
                                                <input name="reason" required minlength="3" placeholder="Reason (required)" class="{{ $field }} w-full" aria-label="Reason">
                                                <button class="w-full px-3 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save</button>
                                            </form>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="10" class="px-3 py-6 text-center text-gray-500">No rows match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $rows->links() }}
            </div>

            <div class="grid lg:grid-cols-2 gap-4">
                <x-bar-chart :data="$rateChart" title="Attendance rate, last 30 days" unit="%" :max="100" />
                <x-bar-chart :data="$lateChart" title="Late arrivals by department, last 30 days" />
            </div>
        </div>
    </div>

    <script>
        // Swap in a fresh copy of today's table every 60 s (same filters, same page).
        setInterval(async () => {
            const box = document.getElementById('attendance-table');
            if (!box || box.dataset.live !== '1' || document.activeElement?.closest('form')) return;
            // An open status form would be wiped by the swap.
            if ([...box.querySelectorAll('form[data-status-form]')].some(f => f.offsetParent !== null)) return;
            try {
                const r = await fetch(location.href, { headers: { Accept: 'text/html' } });
                if (!r.ok) return;
                const fresh = new DOMParser().parseFromString(await r.text(), 'text/html').getElementById('attendance-table');
                if (fresh) box.innerHTML = fresh.innerHTML;
            } catch (e) {}
        }, 60000);

        function overviewCards(initial, url) {
            return {
                data: initial,
                init() {
                    setInterval(async () => {
                        try {
                            const r = await fetch(url, { headers: { Accept: 'application/json' } });
                            if (r.ok) this.data = await r.json();
                        } catch (e) {}
                    }, 60000);
                },
            };
        }
    </script>
</x-app-layout>
