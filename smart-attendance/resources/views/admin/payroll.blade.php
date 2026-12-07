<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Payroll export</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')
    @php($p = $start->toDateString())

    <div class="py-6">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4 text-sm">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3" role="status">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3" role="alert">{{ $errors->first() }}</div>
            @endif

            <div class="bg-white shadow rounded-xl p-4 flex flex-wrap items-end gap-3">
                <form method="GET" class="flex items-end gap-2">
                    <label class="flex flex-col">
                        <span class="font-medium">Pay period</span>
                        <select name="period" class="{{ $field }}" onchange="this.form.submit()">
                            @foreach ($periods as [$ps, $pe])
                                <option value="{{ $ps->toDateString() }}" @selected($ps->eq($start))>{{ $ps->format('d M Y') }} &ndash; {{ $pe->format('d M Y') }}</option>
                            @endforeach
                        </select>
                    </label>
                    <noscript><button class="px-3 py-2 bg-gray-800 text-white rounded-lg">Show</button></noscript>
                </form>
                <a href="{{ route('admin.payroll.export', ['period' => $p, 'format' => 'csv']) }}" class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Download CSV</a>
                <a href="{{ route('admin.payroll.export', ['period' => $p, 'format' => 'xlsx']) }}" class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Download Excel</a>

                <div class="ml-auto">
                    @if ($lock)
                        <form method="POST" action="{{ route('admin.payroll.unlock') }}" class="flex gap-2 items-center">
                            @csrf
                            <input type="hidden" name="period" value="{{ $p }}">
                            <span class="px-2 py-1 rounded-full bg-amber-100 text-amber-800">Locked {{ $lock->locked_at->format('d M Y H:i') }} by {{ $lock->locker?->name ?? 'unknown' }}</span>
                            <input name="reason" placeholder="Reason to unlock (required)" class="{{ $field }}" required minlength="5" aria-label="Reason to unlock">
                            <button class="px-3 py-2 bg-gray-700 text-white rounded-lg">Unlock</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('admin.payroll.lock') }}" onsubmit="return confirm('Lock this pay period? Exports will use the figures as of now.')">
                            @csrf
                            <input type="hidden" name="period" value="{{ $p }}">
                            <button class="px-4 py-2 bg-amber-600 text-white rounded-lg">Lock period</button>
                        </form>
                    @endif
                </div>
            </div>

            @if ($changedSinceLock)
                <div class="bg-amber-50 text-amber-900 rounded-lg p-3" role="alert">
                    Attendance in this period has changed since it was locked. The figures below and the exports are the locked ones; unlock and lock again to take the changes.
                </div>
            @endif

            <p class="text-gray-500">Hours are worked minutes / 60. Overtime = minutes above the daily threshold in Settings; the multiplier is shown for payroll, no pay is calculated here. Column layout: docs/payroll-export.md.</p>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead class="bg-gray-50 text-left">
                        <tr>
                            @foreach (['Employee ID', 'Name', 'Department', 'Worked', 'Late', 'Late min', 'Absent', 'Leave', 'Leave by type', 'Auth. absence', 'Holiday', 'Pending review', 'Missing check-out', 'Hours', 'Overtime h'] as $h)
                                <th class="px-3 py-2 font-medium">{{ $h }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($rows as $r)
                            <tr>
                                <td class="px-3 py-2">{{ $r['employee_id'] }}</td>
                                <td class="px-3 py-2">{{ $r['name'] }}</td>
                                <td class="px-3 py-2">{{ $r['department'] }}</td>
                                @foreach (['days_worked', 'late_count', 'late_minutes', 'absent_days', 'approved_leave_days', 'leave_days_by_type', 'authorised_absence_days', 'holiday_days', 'pending_review_days', 'missing_checkout_days', 'work_hours', 'overtime_hours'] as $c)
                                    <td class="px-3 py-2 {{ $c === 'pending_review_days' && $r[$c] ? 'text-amber-700 font-medium' : '' }}">{{ $r[$c] }}</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="15" class="p-6 text-center text-gray-500">No employees.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($history->isNotEmpty())
                <div class="bg-white shadow rounded-xl p-4">
                    <div class="font-medium mb-2">Lock history</div>
                    <ul class="space-y-1 text-gray-600">
                        @foreach ($history as $h)
                            <li>
                                Locked {{ $h->locked_at->format('d M Y H:i') }} by {{ $h->locker?->name ?? 'unknown' }}
                                @if ($h->unlocked_at)
                                    &middot; unlocked {{ $h->unlocked_at->format('d M Y H:i') }} by {{ $h->unlocker?->name ?? 'unknown' }}: {{ $h->unlock_reason }}
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
