<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ config('app.name') }}</h2>
    </x-slot>

    @php
        $user = auth()->user();
        $grid = 'grid gap-4 sm:grid-cols-2 lg:grid-cols-3';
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
            <x-home-section title="Attendance" color="indigo">
                @php($leavePending = $user->can('manage-employees') ? \App\Models\Leave::where('status', 'pending')->count() : 0)
                @can('use-attendance')
                    <div class="{{ $grid }}">
                        <x-home-tile primary color="indigo" :href="route('attendance.show')" title="Check in / Check out" />
                        <x-home-tile :href="route('attendance.mine')" title="My attendance" />
                        @if (\App\Models\Setting::get('leave_requests_enabled'))
                            <x-home-tile :href="route('leaves.mine')" title="My leave" />
                        @endif
                        <x-home-tile :href="route('corrections.index')" title="Correction & appeal">
                            @if ($user->unreadNotifications()->whereIn('type', \App\Http\Controllers\CorrectionController::NOTIFICATION_TYPES)->exists()) <span class="ml-1 px-2 rounded-full bg-indigo-600 text-white text-xs">new</span> @endif
                        </x-home-tile>
                        <x-home-tile :href="route('sop.index')" title="SOP videos" />
                    </div>
                @else
                    {{-- SOP videos are for everyone signed in, also accounts that do not scan. --}}
                    <div class="{{ $grid }}"><x-home-tile :href="route('sop.index')" title="SOP videos" /></div>
                @endcan

                @if ($user->can('view-all-attendance') || $user->can('review-attendance') || $user->can('correct-attendance') || $user->can('view-reports') || $user->can('manage-employees'))
                    <x-home-section title="Manage attendance" color="indigo" class="pt-4" /> {{-- R32: a big heading, as the sections --}}
                    <div class="{{ $grid }}">
                        @can('view-all-attendance')
                            <x-home-tile :href="route('admin.attendance.index')" title="Attendance dashboard" />
                        @endcan
                        @if ($user->can('review-attendance') || $user->can('correct-attendance'))
                            <x-home-tile :href="route($user->can('review-attendance') ? 'admin.review.index' : 'admin.corrections.index')" title="Review & corrections">
                                @php($waiting = $user->can('review-attendance') ? app(\App\Services\ReviewService::class)->waitingCount() : 0)
                                @if ($waiting)
                                    <span class="ms-1 inline-flex items-center justify-center min-w-6 px-2 rounded-full bg-amber-500 text-white text-xs" aria-label="{{ $waiting }} waiting for review">{{ $waiting }}</span>
                                @endif
                            </x-home-tile>
                        @endif
                        @can('manage-employees')
                            <x-home-tile :href="route('admin.leaves.index')" title="Leave records">
                                    @if ($leavePending)
                                    <span class="ms-1 inline-flex items-center justify-center min-w-5 px-1.5 rounded-full bg-amber-500 text-white text-xs" aria-label="{{ $leavePending }} pending leave requests">{{ $leavePending }}</span>
                                @endif
                            </x-home-tile>
                        @endcan
                        @can('view-reports')
                            <x-home-tile :href="route('admin.reports.index')" title="Reports" />
                        @endcan
                        @can('manage-employees')
                            <x-home-tile :href="route('admin.payroll.index')" title="Payroll export" />
                        @endcan
                    </div>
                @endif
            </x-home-section>

            {{-- ASSET LOANS --}}
            <x-home-section title="Asset loans" color="amber">
                <div class="{{ $grid }}">
                    <x-home-tile primary color="amber" :href="route('assets.index')" title="Borrow assets" />
                    <x-home-tile :href="route('loans.mine')" title="My loans" />
                </div>

                @if ($user->can('approve-loans') || $user->can('manage-assets'))
                    <x-home-section title="Manage loans" color="amber" class="pt-4" /> {{-- R32: a big heading, as the sections --}}
                    <div class="{{ $grid }}">
                        @can('approve-loans')
                            <x-home-tile :href="route('admin.assets-loans')" title="Assets & Loans">
                                @if ($pendingLoans) <span class="ml-1 px-2 rounded-full bg-amber-600 text-white text-xs">{{ $pendingLoans }} to approve</span> @endif
                            </x-home-tile>
                        @endcan
                        @can('manage-assets')
                            <x-home-tile :href="route('admin.assets.index')" title="Manage assets" />
                        @endcan
                    </div>
                @endif
            </x-home-section>


        </div>
    </div>
</x-app-layout>
