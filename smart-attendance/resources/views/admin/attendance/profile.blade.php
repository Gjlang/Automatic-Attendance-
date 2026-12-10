<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $employee->name }}</h2>
            <a href="{{ route('admin.attendance.index') }}" class="text-sm text-indigo-600">&larr; Dashboard</a>
        </div>
    </x-slot>

    @php
        $hm = fn ($m) => intdiv((int) $m, 60).'h '.((int) $m % 60).'m';
        $t = $month['totals'];
    @endphp

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <div class="grid md:grid-cols-3 gap-4">
                <section class="bg-white shadow rounded-xl p-4 text-sm space-y-1">
                    <h3 class="font-semibold mb-1">Employee</h3>
                    <div>ID {{ $employee->employee_id }} &middot; {{ $employee->department?->name ?? 'No department' }}</div>
                    <div>{{ $employee->position }}</div>
                    <div>Status: {{ $employee->status }}</div>
                    <div>Schedule today: {{ $schedule ? $schedule->name.' ('.substr($schedule->start_time, 0, 5).'-'.substr($schedule->end_time, 0, 5).')' : '-' }}</div>
                    <div class="pt-2 font-medium">Trusted devices</div>
                    @forelse ($devices as $d)
                        <div class="text-xs {{ $d->revoked_at ? 'line-through text-gray-400' : '' }}">{{ \Illuminate\Support\Str::limit($d->label, 60) }} &middot; last {{ $d->last_seen_at?->uiDateTime() }}</div>
                    @empty
                        <div class="text-xs text-gray-500">None</div>
                    @endforelse
                </section>

                <section class="bg-white shadow rounded-xl p-4 text-sm md:col-span-2">
                    <h3 class="font-semibold mb-2">{{ now()->format('F Y') }} summary</h3>
                    <div class="grid grid-cols-3 sm:grid-cols-6 gap-2 text-center">
                        @foreach (['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'on_leave' => 'Leave', 'holiday' => 'Holiday'] as $k => $label)
                            <div class="rounded-lg bg-gray-50 p-2"><div class="text-xl font-semibold">{{ $t[$k] }}</div><div class="text-xs">{{ $label }}</div></div>
                        @endforeach
                        <div class="rounded-lg bg-gray-50 p-2"><div class="text-xl font-semibold">{{ $hm($t['worked_minutes']) }}</div><div class="text-xs">Worked</div></div>
                    </div>
                </section>
            </div>

            <div class="grid md:grid-cols-2 gap-4">
                <x-bar-chart :data="$lateTrend" title="Late arrivals per week, last 12 weeks" />
                <section class="bg-white shadow rounded-xl p-4 text-sm">
                    <h3 class="font-semibold mb-2">Leave and absences</h3>
                    @forelse ($leaves as $l)
                        <div class="flex flex-wrap items-center gap-2 py-0.5">
                            <a href="{{ route('leaves.form', $l) }}" class="text-indigo-700 underline">{{ \App\Models\LeaveType::labels()[$l->type] ?? ucfirst($l->type) }}</a>
                            <span>{{ $l->start_date->format('d M') }}&ndash;{{ $l->end_date->uiDate() }}</span>
                            <x-status-badge :status="$l->status" />
                        </div>
                    @empty
                        <div class="text-gray-500">No leave records.</div>
                    @endforelse
                    <div class="mt-2 font-medium">Absent days (last year): {{ $absences->count() }}</div>
                    <div class="text-xs text-gray-500">{{ $absences->map(fn ($d) => $d->work_date->format('d M'))->join(', ') }}</div>
                </section>
            </div>

            {{-- History tabs --}}
            <section class="bg-white shadow rounded-xl p-4 text-sm">
                <nav class="flex gap-4 mb-3 border-b" aria-label="History period">
                    @foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $key => $label)
                        <a href="?tab={{ $key }}" class="pb-2 {{ $tab === $key ? 'border-b-2 border-indigo-600 font-semibold' : 'text-gray-500' }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <div class="overflow-x-auto">
                    @if ($tab === 'daily')
                        <table class="min-w-full">
                            <thead class="text-left text-gray-500"><tr><th>Date</th><th>In</th><th>Out</th><th>Hours</th><th>Status</th></tr></thead>
                            <tbody class="divide-y">
                                @forelse ($daily as $d)
                                    <tr class="{{ $d->day_status === 'late' ? 'bg-red-50 text-red-900' : '' }}"><td class="py-1">@can('correct-attendance')<a href="{{ route('admin.days.show', $d) }}" class="text-indigo-600">{{ $d->work_date->format('D d M') }}</a>@else{{ $d->work_date->format('D d M') }}@endcan</td><td>{{ $d->checkIn?->server_time?->format('H:i') ?? '–' }}</td>
                                        <td>{{ $d->checkOut?->server_time?->format('H:i') ?? '–' }}</td><td>{{ $d->total_minutes !== null ? $hm($d->total_minutes) : '' }}</td>
                                        <td><x-status-badge :status="$d->day_status ?? $d->status" /></td></tr>
                                @empty
                                    <tr><td colspan="5" class="py-2 text-gray-500">No attendance in the last 30 days.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    @else
                        <table class="min-w-full">
                            <thead class="text-left text-gray-500"><tr><th>{{ $tab === 'weekly' ? 'Week of' : 'Month' }}</th><th>Present</th><th>Late</th><th>Absent</th><th>Leave</th><th>Hours</th></tr></thead>
                            <tbody class="divide-y">
                                @forelse ($tab === 'weekly' ? $weekly : $monthly as $p)
                                    <tr><td class="py-1">{{ $p['period'] }}</td><td>{{ $p['present'] }}</td><td>{{ $p['late'] }}</td><td>{{ $p['absent'] }}</td><td>{{ $p['on_leave'] }}</td><td>{{ $hm($p['minutes']) }}</td></tr>
                                @empty
                                    <tr><td colspan="6" class="py-2 text-gray-500">No data.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    @endif
                </div>
            </section>

            @if ($showDetails)
                {{-- Raw evidence: never shown to Management (view-verification-details) --}}
                <section class="bg-white shadow rounded-xl p-4 text-sm">
                    <h3 class="font-semibold mb-2">Verification history (last 20 scans)</h3>
                    <div class="overflow-x-auto">
                        <table class="min-w-full">
                            <thead class="text-left text-gray-500">
                                <tr><th>When</th><th>Type</th><th>Result</th><th>GPS (best reading)</th><th>Distance / accuracy</th><th>GPS flags</th><th>Face</th><th>Liveness</th><th>Photo</th></tr>
                            </thead>
                            <tbody class="divide-y align-top">
                                @foreach ($attempts as $a)
                                    @php
                                        $best = $a->gpsReadings->sortBy('accuracy_m')->first();
                                        $photo = $a->faceVerifications->first(fn ($f) => $photoUrls->has($f->id));
                                    @endphp
                                    <tr>
                                        <td class="py-1 whitespace-nowrap">{{ $a->server_time->uiDateTime() }}</td>
                                        <td>{{ $a->type }}</td>
                                        <td>{{ $a->final_result }}</td>
                                        <td class="text-xs">{{ $best ? number_format($best->latitude, 6).', '.number_format($best->longitude, 6) : '–' }}</td>
                                        <td>{{ $a->distance_m !== null ? round($a->distance_m, 1).' m' : '–' }} / {{ $a->accuracy_m !== null ? round($a->accuracy_m).' m' : '–' }}{{ $a->location_borderline ? ' (borderline)' : '' }}</td>
                                        <td class="text-xs">{{ implode(', ', $a->gps_flags ?? []) }}</td>
                                        <td>{{ $a->face_result }} {{ $a->face_score !== null ? '('.$a->face_score.')' : '' }}</td>
                                        <td>{{ $a->liveness_result }} {{ $a->liveness_score !== null ? '('.$a->liveness_score.')' : '' }}</td>
                                        <td>@if ($photo) <a href="{{ $photoUrls[$photo->id] }}" target="_blank" rel="noopener" class="text-indigo-600">View</a> @endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-gray-500 mt-2">Face templates are never shown. Opening a photo is logged.</p>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
