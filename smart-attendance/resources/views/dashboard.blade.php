<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ config('app.name') }}</h2>
    </x-slot>

    @php
        $user = auth()->user();
        $grid = 'grid gap-4 sm:grid-cols-2 lg:grid-cols-3';
        $sub = 'text-xs font-semibold uppercase tracking-wide text-gray-400 pt-2';
        $pendingLoans = $user->can('approve-loans') ? \App\Models\LoanRequest::where('status', 'pending')->count() : 0;
    @endphp

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-10">

            {{-- Emails are queued and sent by the every-minute cron: say so when that cron has stopped. --}}
            @can('manage-settings')
                @if (rescue(fn () => app(\App\Services\HealthService::class)->queueStuck(), false, false))
                    <div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-800">
                        <strong>Emails are not being sent.</strong> Messages have been waiting more than 10 minutes, so the every-minute
                        cron job (queue:work / schedule:run) is probably not running. Check cPanel &gt; Cron Jobs.
                    </div>
                @endif
            @endcan

            {{-- SETUP: shown to settings admins until every checkable step is done. --}}
            @can('manage-settings')
                @php
                    $setup = [
                        ['Set the office location and radius', \App\Models\Setting::get('office_latitude') !== null && \App\Models\Setting::get('office_longitude') !== null, route('admin.gps-calibration')],
                        ['Create a work schedule', \App\Models\WorkSchedule::exists(), route('admin.schedules.index')],
                        ['Add employees (one by one or CSV import)', \App\Models\User::role('Employee')->exists(), route('admin.employees.import')],
                        ['Use the real face check (not the test driver)', config('attendance.face.driver') !== 'fake', route('admin.settings.edit').'#face'],
                    ];
                    $setupLeft = collect($setup)->reject(fn ($s) => $s[1])->count();
                @endphp
                @if ($setupLeft)
                    <section class="bg-white shadow rounded-2xl p-5 space-y-3" data-testid="setup-checklist" aria-labelledby="setup-title">
                        <h3 id="setup-title" class="font-semibold">Finish setting up <span class="text-sm font-normal text-gray-500">&middot; {{ $setupLeft }} step(s) left</span></h3>
                        <ol class="space-y-2 text-sm">
                            @foreach ($setup as [$label, $done, $href])
                                <li class="flex items-center gap-2">
                                    <span class="{{ $done ? 'text-green-600' : 'text-gray-400' }}" aria-hidden="true">{{ $done ? '✓' : '○' }}</span>
                                    <a href="{{ $href }}" class="{{ $done ? 'text-gray-500 line-through' : 'text-indigo-700 font-medium' }}">{{ $label }}</a>
                                    <span class="sr-only">{{ $done ? '(done)' : '(to do)' }}</span>
                                </li>
                            @endforeach
                            <li class="flex items-center gap-2"><span class="text-gray-400" aria-hidden="true">○</span>
                                <a href="{{ route('admin.qr') }}" class="text-indigo-700 font-medium">Print the office QR code and put it at the entrance</a></li>
                        </ol>
                    </section>
                @endif
            @endcan

            {{-- TODAY: the one thing staff come here for, first. --}}
            @can('use-attendance')
                @php($today = app(\App\Services\AttendanceService::class)->state($user))
                @php($late = ($today['day'] ?? null)?->day_status === 'late')
                <a href="{{ route('attendance.show') }}" data-testid="today-card"
                    class="flex items-center justify-between gap-4 rounded-2xl p-5 shadow text-white {{ $today['mode'] === 'checkin' ? 'bg-brand-600 hover:bg-brand-700' : ($today['mode'] === 'checkout' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-gray-700 hover:bg-gray-800') }}">
                    <div>
                        <div class="text-sm opacity-80">Today &middot; {{ now()->format('D d M') }}</div>
                        <div class="text-lg font-semibold">
                            @if ($today['mode'] === 'checkin')
                                Not checked in yet
                            @elseif ($today['mode'] === 'checkout')
                                Checked in {{ $today['day']->opened_at->format('H:i') }}@if ($late) <span class="ml-1 px-2 py-0.5 rounded-full bg-red-600 text-xs">LATE</span>@endif
                            @else
                                In {{ $today['day']->opened_at->format('H:i') }} &middot; Out {{ $today['day']->closed_at?->format('H:i') }}
                            @endif
                        </div>
                    </div>
                    <span class="shrink-0 rounded-xl bg-white/20 px-4 py-2 font-semibold">
                        {{ ['checkin' => 'Check in', 'checkout' => 'Check out'][$today['mode']] ?? 'Done today' }} &rarr;
                    </span>
                </a>
            @endcan

            {{-- ATTENDANCE --}}
            <x-home-section title="Attendance" subtitle="Check in and out, and your attendance record." color="indigo">
                @php($leavePending = $user->can('manage-employees') ? \App\Models\Leave::where('status', 'pending')->count() : 0)
                @can('use-attendance')
                    <div class="{{ $grid }}">
                        <x-home-tile primary color="indigo" :href="route('attendance.show')" title="Check in / Check out" text="Same page for morning and evening." />
                        <x-home-tile :href="route('attendance.mine')" title="My attendance" text="This month: calendar, times and totals." />
                        @if (\App\Models\Setting::get('leave_requests_enabled'))
                            <x-home-tile :href="route('leaves.mine')" title="My leave" text="Request leave and see HR's decision." />
                        @endif
                        <x-home-tile :href="route('corrections.index')" title="Correction requests" text="Forgot to scan? Ask HR to fix it.">
                            @if ($user->unreadNotifications()->whereIn('type', \App\Http\Controllers\CorrectionController::NOTIFICATION_TYPES)->exists()) <span class="ml-1 px-2 rounded-full bg-indigo-600 text-white text-xs">new</span> @endif
                        </x-home-tile>
                        @can('manage-employees')
                            <x-home-tile :href="route('admin.leaves.index')" title="Leave records" text="Everyone's leave forms: review, sign and approve.">
                                @if ($leavePending)
                                    <span class="ms-1 inline-flex items-center justify-center min-w-5 px-1.5 rounded-full bg-amber-500 text-white text-xs" aria-label="{{ $leavePending }} pending leave requests">{{ $leavePending }}</span>
                                @endif
                            </x-home-tile>
                        @endcan
                    </div>
                @endcan

                @if ($user->can('view-all-attendance') || $user->can('review-attendance') || $user->can('correct-attendance') || $user->can('view-reports') || $user->can('manage-employees'))
                    <p class="{{ $sub }}">Manage attendance</p>
                    <div class="{{ $grid }}">
                        @can('view-all-attendance')
                            <x-home-tile :href="route('admin.attendance.index')" title="Attendance dashboard" text="Today's overview, all employees, charts." />
                        @endcan
                        @can('review-attendance')
                            <x-home-tile :href="route('admin.review.index')" title="Review queue" text="Rejected, pending and flagged scans.">
                                @php($waiting = app(\App\Services\ReviewService::class)->waitingCount())
                                @if ($waiting)
                                    <span class="ms-1 inline-flex items-center justify-center min-w-6 px-2 rounded-full bg-amber-500 text-white text-xs" aria-label="{{ $waiting }} waiting for review">{{ $waiting }}</span>
                                @endif
                            </x-home-tile>
                        @endcan
                        @can('view-attendance-photos')
                            <x-home-tile :href="route('admin.photos.index')" title="Check photos" text="Compare each scan selfie with the registered face." />
                        @endcan
                        @can('correct-attendance')
                            <x-home-tile :href="route('admin.corrections.index')" title="Corrections" text="Employee requests and authorised absences." />
                        @endcan
                        @can('manage-employees')
                            <x-home-tile :href="route('admin.leaves.index')" title="Leave records" text="Record, approve, reject or cancel leave.">
                                    @if ($leavePending)
                                    <span class="ms-1 inline-flex items-center justify-center min-w-5 px-1.5 rounded-full bg-amber-500 text-white text-xs" aria-label="{{ $leavePending }} pending leave requests">{{ $leavePending }}</span>
                                @endif
                            </x-home-tile>
                        @endcan
                        @can('view-reports')
                            <x-home-tile :href="route('admin.reports.index')" title="Reports" text="Attendance, late, absences, hours, verification failures." />
                        @endcan
                        @can('manage-employees')
                            <x-home-tile :href="route('admin.payroll.index')" title="Payroll export" text="Per pay period: days, late, absences, leave, hours, overtime. Lock when final." />
                        @endcan
                    </div>
                @endif
            </x-home-section>

            {{-- ASSET LOANS --}}
            <x-home-section title="Asset loans" subtitle="Borrow laptops, cameras and phones." color="amber">
                <div class="{{ $grid }}">
                    <x-home-tile primary color="amber" :href="route('assets.index')" title="Borrow assets" text="See what is free and book up to 3 items." />
                    <x-home-tile :href="route('loans.mine')" title="My loans" text="Return or cancel, and your borrowing history." />
                </div>

                @if ($user->can('approve-loans') || $user->can('manage-assets'))
                    <p class="{{ $sub }}">Manage loans</p>
                    <div class="{{ $grid }}">
                        @can('approve-loans')
                            <x-home-tile :href="route('admin.assets-loans')" title="Assets & Loans" text="Requests to approve, active and overdue loans, stock and history in one page.">
                                @if ($pendingLoans) <span class="ml-1 px-2 rounded-full bg-amber-600 text-white text-xs">{{ $pendingLoans }} to approve</span> @endif
                            </x-home-tile>
                        @endcan
                        @can('manage-assets')
                            <x-home-tile :href="route('admin.assets.index')" title="Manage assets" text="Add stock, categories, CSV import." />
                        @endcan
                    </div>
                @endif
            </x-home-section>

            {{-- SOP VIDEOS: everyone signed in --}}
            <x-home-section title="SOP videos" subtitle="How-to videos for company procedures." color="gray">
                <div class="{{ $grid }}">
                    <x-home-tile :href="route('sop.index')" title="SOP videos" text="Watch the standard operating procedure videos." />
                </div>
            </x-home-section>

            {{-- PEOPLE (HR) --}}
            @can('manage-employees')
                <x-home-section title="People" subtitle="Employees, schedules, holidays and leave." color="gray">
                    <div class="{{ $grid }}">
                        <x-home-tile :href="route('admin.employees.index')" title="Employees" text="Add and manage accounts and roles." />
                        <x-home-tile :href="route('admin.departments.index')" title="Departments" text="Teams employees belong to." />
                        <x-home-tile :href="route('admin.schedules.index')" title="Work schedules" text="Start, end and grace minutes." />
                        <x-home-tile :href="route('admin.holidays.index')" title="Holidays" text="Public and company holidays." />
                    </div>
                </x-home-section>
            @endcan

            {{-- SETTINGS & PRIVACY --}}
            <x-home-section title="Settings and privacy" color="gray">
                <div class="{{ $grid }}">
                    <x-home-tile :href="route('privacy.show')" title="Privacy" text="What is collected, how long it is kept, download your data." />
                    @can('manage-settings')
                        <x-home-tile :href="route('admin.privacy.index')" title="Privacy officer" text="Requests, legal holds, retention, who can see what." />
                        <x-home-tile :href="route('admin.settings.edit')" title="Settings" text="Check-out strictness, GPS values, windows." />
                        <x-home-tile :href="route('admin.gps-calibration')" title="GPS calibration" text="Measure GPS at the office and set radius." />
                        @can('view-face-data')
                            <x-home-tile :href="route('admin.liveness-lab')" title="Liveness test lab" text="Compare live face, photo and screen scores." />
                        @endcan
                        <x-home-tile :href="route('admin.qr')" title="Office QR code" text="Print once and put it at the entrance." />
                    @endcan
                    @can('export-logs')
                        <x-home-tile :href="route('admin.logs.index')" title="Logs and export" text="Every log, searchable, exportable as one workbook." />
                    @endcan
                </div>
            </x-home-section>
        </div>
    </div>
</x-app-layout>
