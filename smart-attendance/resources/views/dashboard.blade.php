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
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-10">

            {{-- ATTENDANCE --}}
            <x-home-section title="Attendance" subtitle="Check in and out, and your attendance record." color="indigo">
                @can('use-attendance')
                    <div class="{{ $grid }}">
                        <x-home-tile primary color="indigo" :href="route('attendance.show')" title="Check in / Check out" text="Same page for morning and evening." />
                        <x-home-tile :href="route('attendance.mine')" title="My attendance" text="This month: calendar, times and totals." />
                        @if (\App\Models\Setting::get('leave_requests_enabled'))
                            <x-home-tile :href="route('leaves.mine')" title="My leave" text="Request leave and see HR's decision." />
                        @endif
                        <x-home-tile :href="route('corrections.index')" title="Correction requests" text="Forgot to scan? Ask HR to fix it.">
                            @if ($user->unreadNotifications()->count()) <span class="ml-1 px-2 rounded-full bg-indigo-600 text-white text-xs">new</span> @endif
                        </x-home-tile>
                    </div>
                @endcan

                @if ($user->can('view-all-attendance') || $user->can('review-attendance') || $user->can('correct-attendance') || $user->can('view-reports'))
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

            {{-- PEOPLE (HR) --}}
            @can('manage-employees')
                <x-home-section title="People" subtitle="Employees, schedules, holidays and leave." color="gray">
                    <div class="{{ $grid }}">
                        <x-home-tile :href="route('admin.employees.index')" title="Employees" text="Add and manage accounts and roles." />
                        <x-home-tile :href="route('admin.departments.index')" title="Departments" text="Teams employees belong to." />
                        <x-home-tile :href="route('admin.schedules.index')" title="Work schedules" text="Start, end and grace minutes." />
                        <x-home-tile :href="route('admin.holidays.index')" title="Holidays" text="Public and company holidays." />
                        <x-home-tile :href="route('admin.leaves.index')" title="Leave records" text="Record, approve, reject or cancel leave.">
                            @php($leavePending = \App\Models\Leave::where('status', 'pending')->count())
                            @if ($leavePending)
                                <span class="ms-1 inline-flex items-center justify-center min-w-5 px-1.5 rounded-full bg-amber-500 text-white text-xs" aria-label="{{ $leavePending }} pending leave requests">{{ $leavePending }}</span>
                            @endif
                        </x-home-tile>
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
