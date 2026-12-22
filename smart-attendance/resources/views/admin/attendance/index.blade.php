<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Attendance dashboard</h2>
            {{-- Two groups: the table on screen, and a whole month. One "Download / Print" button on phones. (Kept inline on purpose: a short php directive here breaks the php block below.) --}}
            <div x-data="{ open: false }" class="flex flex-wrap items-center gap-2 text-sm">
                <button type="button" @click="open = !open" :aria-expanded="open" class="sm:hidden px-3 py-2 bg-white border rounded-lg">Download / Print <span aria-hidden="true">&#9662;</span></button>
                <div :class="open ? '!flex' : ''" class="hidden sm:flex flex-wrap items-center gap-x-4 gap-y-2 w-full sm:w-auto">
                    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Download this table">
                        <span class="text-gray-500">This table:</span>
                        @foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $fmt => $name)
                            <a href="{{ route('admin.attendance.export', array_filter($filters, fn ($v) => $v !== null && $v !== '') + ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'format' => $fmt]) }}" class="px-3 py-2 bg-white border rounded-lg hover:bg-gray-50">{{ $name }}</a>
                        @endforeach
                    </div>
                    {{-- Whole month for the people matching the filters on screen (Print opens a print page). --}}
                    <form method="GET" action="{{ route('admin.attendance.print') }}" target="_blank" class="flex flex-wrap items-center gap-2" role="group" aria-label="Whole month">
                        @foreach ($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                        <input type="hidden" name="autoprint" value="1">
                        <label class="text-gray-500" for="print-month">Whole month:</label>
                        <input id="print-month" type="month" name="month" value="{{ $month->format('Y-m') }}" required class="rounded-lg border-gray-300 text-sm">
                        <button class="px-3 py-2 bg-indigo-600 text-white rounded-lg">Print month</button>
                        <button name="format" value="xlsx" formaction="{{ route('admin.attendance.export-month') }}" formtarget="_self" class="px-3 py-2 bg-white border rounded-lg hover:bg-gray-50" aria-label="Month Excel">Excel</button>
                    </form>
                </div>
                @can('review-attendance')
                    <a href="{{ route('admin.review.index') }}" @class(['px-3 py-2 rounded-lg', 'bg-amber-500 text-white' => $overview['pending'] > 0, 'bg-white border text-gray-700 hover:bg-gray-50' => $overview['pending'] == 0])>Review queue ({{ $overview['pending'] }} pending today)</a>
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
        // One day, default sort: arrival order (DashboardService::arrivalOrder), so No. = who came first.
        $arrival = $from->eq($to) && empty($filters['sort']);
    @endphp

    <div class="py-6">
        {{-- The grid uses the whole screen width; the list keeps the usual page width. --}}
        <div class="{{ $layout === 'grid' ? 'max-w-none' : 'max-w-7xl' }} mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <x-flash />
            {{-- Overview for today, refreshed every 60 s from a small endpoint --}}
            <section x-data="overviewCards(@js($overview), '{{ route('admin.attendance.overview') }}')" aria-labelledby="today-heading">
                <div class="flex items-baseline justify-between mb-2">
                    <h3 id="today-heading" class="font-semibold">Today &middot; {{ now()->uiDay() }}</h3>
                    <span class="text-xs text-gray-500">Updated <span x-text="data.generated_at.slice(11, 16)"></span></span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
                    @foreach ($cards as $key => [$label, $filter])
                        {{-- Cards always count today, so they link to today and are highlighted only while the table shows today. --}}
                        <a href="{{ $filter ? route('admin.attendance.index', ['status' => $filter]) : route('admin.attendance.index') }}"
                            class="block bg-white shadow rounded-xl p-4 hover:ring-2 hover:ring-indigo-300 {{ ($filters['status'] ?? null) === $filter && $filter && $from->isToday() && $to->isToday() ? 'ring-2 ring-indigo-500' : '' }}">
                            <div class="text-2xl font-semibold" x-text="data.{{ $key }}">{{ $overview[$key] }}</div>
                            <div class="text-sm text-gray-600">{{ $label }}</div>
                        </a>
                    @endforeach
                    <div class="bg-indigo-600 text-white shadow rounded-xl p-4">
                        <div class="text-2xl font-semibold"><span x-text="data.attendance_pct ?? '-'">{{ $overview['attendance_pct'] ?? '-' }}</span>%</div>
                        <div class="text-sm opacity-90">Attendance (leave and holidays excluded)</div>
                    </div>
                </div>
                @unless ($from->isToday() && $to->isToday())
                    <p class="mt-2 text-xs text-gray-500">These cards count today. The table below shows {{ $from->eq($to) ? $from->uiDay() : $from->format('d M').' – '.$to->uiDate() }}.</p>
                @endunless
            </section>

            {{-- Quick dates: one click, other filters kept --}}
            @php
                $range = fn ($a, $b) => request()->fullUrlWithQuery(['from' => $a->toDateString(), 'to' => $b->toDateString(), 'page' => null]);
                $quick = $presets; // DashboardService::presets(): the same ranges everywhere
                $single = $from->eq($to);
                $deptName = ($filters['department_id'] ?? null) ? $departments->firstWhere('id', $filters['department_id'])?->name : null;
                // Active filters as removable chips (dates only when not the default "today").
                $chips = array_filter([
                    'from' => ! ($single && $from->isToday()) ? ['Dates', $single ? $from->uiDate() : $from->format('d M').' – '.$to->uiDate()] : null,
                    'q' => ($filters['q'] ?? null) ? ['Search', $filters['q']] : null,
                    'department_id' => $deptName ? ['Department', $deptName] : null,
                    'status' => ($filters['status'] ?? null) ? ['Status', \App\Support\Status::label($filters['status'])] : null,
                    'verification' => ($filters['verification'] ?? null) ? ['Verification', \App\Support\Status::label($filters['verification'])] : null,
                    'needs_review' => ! empty($filters['needs_review']) ? ['Needs review', 'yes'] : null,
                ]);
            @endphp
            <nav class="flex flex-wrap items-center gap-2 text-sm" aria-label="Quick date filter">
                @if ($single)
                    <a href="{{ $range($from->copy()->subDay(), $from->copy()->subDay()) }}" class="px-3 py-1.5 bg-white shadow rounded-lg" aria-label="Previous day">&larr;</a>
                    <span class="px-2 font-medium">{{ $from->uiDay() }}</span>
                    <a href="{{ $range($from->copy()->addDay(), $from->copy()->addDay()) }}" class="px-3 py-1.5 bg-white shadow rounded-lg" aria-label="Next day">&rarr;</a>
                @else
                    <span class="px-2 font-medium">{{ $from->format('d M') }} – {{ $to->uiDate() }}</span>
                @endif
                @foreach ($quick as $label => [$a, $b])
                    @php($on = $from->eq($a) && $to->eq($b))
                    <a href="{{ $range($a, $b) }}" @class(['px-3 py-1.5 rounded-full border', 'bg-indigo-600 text-white border-indigo-600' => $on, 'bg-white text-gray-700' => ! $on])
                       @if ($on) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </nav>

            {{-- Filters --}}
            {{-- Every choice applies at once; typing a name applies on Enter or Apply. Fields wrap instead of being cut off. --}}
            @php($dateError = $errors->first('to') ?: $errors->first('from'))
            <form method="GET" class="bg-white shadow rounded-xl p-4 flex flex-wrap items-end gap-2 text-sm">
                @if ($layout === 'list' && ! $single) <input type="hidden" name="view" value="list"> @endif
                <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Name or ID" class="{{ $field }} flex-1 min-w-[12rem]" aria-label="Search name or employee ID">
                <select name="department_id" class="{{ $field }} min-w-[11rem]" aria-label="Department" data-autosubmit>
                    <option value="">All departments</option>
                    @foreach ($departments as $d)
                        <option value="{{ $d->id }}" @selected(($filters['department_id'] ?? null) == $d->id)>{{ $d->name }}</option>
                    @endforeach
                </select>
                <label class="flex flex-col"><span class="text-xs text-gray-500">From</span>
                    <input type="date" name="from" value="{{ old('from', $from->toDateString()) }}" @class([$field, 'border-red-500 ring-1 ring-red-500' => $dateError])
                           @if ($dateError) aria-invalid="true" aria-describedby="date-error" @endif
                           data-autosubmit data-sync-min="to"></label>
                <label class="flex flex-col"><span class="text-xs text-gray-500">To</span>
                    <input type="date" name="to" value="{{ old('to', $to->toDateString()) }}" @class([$field, 'border-red-500 ring-1 ring-red-500' => $dateError])
                           @if ($dateError) aria-invalid="true" aria-describedby="date-error" @endif data-autosubmit></label>
                <select name="status" class="{{ $field }} min-w-[10rem]" aria-label="Status" data-autosubmit>
                    <option value="">Any status</option>
                    @foreach (\App\Services\DashboardService::STATUS_FILTERS as $s)
                        <option value="{{ $s }}" @selected(($filters['status'] ?? null) === $s)>{{ \App\Support\Status::label($s) }}</option>
                    @endforeach
                </select>
                @if ($showDetails)
                    <select name="verification" class="{{ $field }} min-w-[11rem]" aria-label="Verification result" data-autosubmit>
                        <option value="">Any verification</option>
                        @foreach (\App\Services\DashboardService::VERIFICATION_FILTERS as $v)
                            <option value="{{ $v }}" @selected(($filters['verification'] ?? null) === $v)>{{ \App\Support\Status::label($v) }}</option>
                        @endforeach
                    </select>
                @endif
                <label class="flex items-center gap-1 py-2"><input type="checkbox" name="needs_review" value="1" @checked(! empty($filters['needs_review'])) data-autosubmit> Needs review</label>
                <div class="flex gap-2 ms-auto">
                    <button class="px-4 py-2 bg-gray-800 text-white rounded-lg">Apply</button>
                    <a href="{{ route('admin.attendance.index') }}" class="px-4 py-2 border rounded-lg text-center">Reset</a>
                </div>
                @if ($dateError)
                    <p id="date-error" class="basis-full text-red-700" role="alert">{{ $dateError }} Your other filters were kept.</p>
                @endif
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
            @unless ($single)
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-gray-500">Layout:</span>
                    <div class="inline-flex rounded-lg border bg-white overflow-hidden" role="group" aria-label="Layout">
                        @foreach (['grid' => 'Grid · one row per person', 'list' => 'List · one row per day'] as $key => $label)
                            <a href="{{ request()->fullUrlWithQuery(['view' => $key === 'grid' ? null : 'list', 'page' => null]) }}"
                               @class(['px-3 py-1.5', 'bg-indigo-600 text-white' => $layout === $key, 'text-gray-700 hover:bg-gray-50' => $layout !== $key])
                               @if ($layout === $key) aria-current="true" @endif>{{ $label }}</a>
                        @endforeach
                    </div>
                </div>
            @endunless

            <div id="attendance-table" data-live="{{ $to->isToday() ? '1' : '0' }}">
            @if ($layout === 'grid')
                @include('admin.attendance.partials.grid')
            @else
            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <caption class="sr-only">Employee attendance {{ $from->toDateString() }} to {{ $to->toDateString() }}</caption>
                    <thead class="bg-gray-50 text-left text-gray-500">
                        <tr>
                            <th class="px-2 py-2 w-8 text-right" scope="col"><span title="{{ $arrival ? 'Arrival order' : 'Row' }}">No.</span></th>
                            <th class="px-3 py-2"><a href="{{ $sortLink('name') }}">Employee</a></th>
                            <th class="px-3 py-2 hidden md:table-cell"><a href="{{ $sortLink('department') }}">Department</a></th>
                            @if ($from->ne($to)) <th class="px-3 py-2"><a href="{{ $sortLink('date') }}">Date</a></th> @endif
                            <th class="px-3 py-2"><a href="{{ $sortLink('check_in') }}">In</a></th>
                            <th class="px-3 py-2"><a href="{{ $sortLink('check_out') }}">Out</a></th>
                            @if ($showDetails)
                                @foreach (['Location', 'Face', 'Liveness'] as $h)
                                    <th class="px-3 py-2 hidden lg:table-cell">{{ $h }}<span class="block text-[11px] font-normal text-gray-400">in / out</span></th>
                                @endforeach
                            @endif
                            <th class="px-3 py-2"><a href="{{ $sortLink('status') }}">Status</a></th>
                            <th class="px-3 py-2"><span class="sr-only">Review</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($rows as $row)
                            @if ($arrival && $row['check_in'] === null && ($loop->first || $rows[$loop->index - 1]['check_in'] !== null))
                                <tr class="bg-gray-50" data-testid="not-in-divider"><th colspan="11" scope="rowgroup" class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-600">Not yet checked in / On leave / Absent</th></tr>
                            @endif
                            {{-- Late = checked in after start + grace of their schedule (09:10 for 09:00 with 10 min grace). Marked by the red bar + badge only, so a bad day is not a wall of red. --}}
                            <tr class="{{ $row['status'] === 'late' ? 'border-l-4 border-red-500' : '' }}"
                                @if ($row['status'] === 'late') data-late="1" @endif>
                                <td class="px-2 py-2 text-right tabular-nums text-gray-500" data-testid="row-no">{{ $rows->firstItem() + $loop->index }}</td>
                                <td class="px-3 py-2">
                                    <a class="font-medium text-indigo-700" href="{{ route('admin.employees.attendance', $row['user_id']) }}">{{ $row['name'] }}</a>
                                    <div class="text-xs text-gray-500">{{ $row['employee_id'] }}</div>
                                </td>
                                <td class="px-3 py-2 hidden md:table-cell">{{ $row['department_name'] }}</td>
                                @if ($from->ne($to)) <td class="px-3 py-2 whitespace-nowrap"><time datetime="{{ $row['date'] }}">{{ \Illuminate\Support\Carbon::parse($row['date'])->format($from->year === $to->year ? 'D d M' : 'D d M Y') }}</time></td> @endif
                                <td class="px-3 py-2">{{ $row['check_in'] ?? '–' }}</td>
                                <td class="px-3 py-2">{{ $row['check_out'] ?? '–' }} <span class="block sm:inline text-xs text-gray-500 whitespace-nowrap">{{ $hm($row['total_minutes']) }}</span></td>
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
                                    <span class="px-2 py-0.5 rounded-full text-xs whitespace-nowrap {{ $badge[$row['status']] ?? 'bg-gray-100' }}">{{ \App\Support\Status::label($row['status']) }}</span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap space-y-1">
                                    @if ($row['needs_review'] && $row['day_id'] && $canReview)
                                        {{-- Opens this person's photos with Approve / Reject for this day --}}
                                        <a href="{{ $canPhotos ? route('admin.days.photos', $row['day_id']) : route('admin.review.index') }}"
                                           class="inline-block px-2 py-1 rounded-md bg-amber-500 text-white text-xs font-semibold">Review: in or not?</a>
                                    @elseif ($row['needs_review'])
                                        <span class="text-amber-600" title="Needs review">&#9873;</span><span class="sr-only">Needs review</span>
                                    @elseif ($row['day_id'] && $canPhotos)
                                        <a href="{{ route('admin.days.photos', $row['day_id']) }}" class="inline-block text-xs font-semibold text-indigo-700 hover:underline">Check photo</a>
                                    @endif
                                    @if ($canChange && $row['day_id'])
                                        <a href="{{ route('admin.days.show', $row['day_id']) }}" class="block text-xs text-gray-600 hover:text-gray-900 hover:underline" data-testid="edit-times">Edit check-in / out time</a>
                                    @endif
                                    @if ($canChange)
                                        <div x-data="{ open: false }">
                                            <button type="button" @click="open = !open" :aria-expanded="open" class="text-xs text-gray-600 hover:text-gray-900 hover:underline">Change status</button>
                                            {{-- Inline, not a popover: the table box scrolls sideways and would clip it --}}
                                            <form x-show="open" x-cloak data-status-form method="POST" action="{{ route('admin.attendance.status') }}"
                                                  class="mt-1 w-60 bg-gray-50 border rounded-xl p-3 space-y-2 text-left">
                                                @csrf
                                                <input type="hidden" name="user_id" value="{{ $row['user_id'] }}">
                                                <input type="hidden" name="work_date" value="{{ $row['date'] }}">
                                                <div class="text-xs text-gray-500">{{ $row['name'] }} · {{ $row['date'] }}</div>
                                                <select name="status" class="{{ $field }} w-full" aria-label="New status">
                                                    @foreach (\App\Services\CorrectionService::MANUAL_STATUSES as $s)
                                                        <option value="{{ $s }}" @selected($row['status'] === $s)>{{ \App\Support\Status::label($s) }}</option>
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
                            <tr><td colspan="11" class="px-3 py-6 text-center text-gray-500">No rows match these filters.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $rows->links() }}
            @endif
            </div>

            <div class="grid lg:grid-cols-2 gap-4">
                <x-bar-chart :data="$rateChart" title="Attendance rate, last 30 days" unit="%" :max="100" />
                <x-bar-chart :data="$lateChart" title="Late arrivals by department, last 30 days" />
            </div>
        </div>
    </div>

    <script nonce="{{ Vite::cspNonce() }}">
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
