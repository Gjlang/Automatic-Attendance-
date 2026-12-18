@php
    $user = Auth::user();
    // One menu for desktop dropdowns and the phone menu. Item: [label, route, gate(s) (all required), active pattern(s)].
    $groups = [
        'Attendance' => [
            ['Attendance dashboard', 'admin.attendance.index', 'view-all-attendance', 'admin.attendance.*'],
            ['Leave records', 'admin.leaves.index', 'manage-employees', 'admin.leaves.*'],
            ['Leave roster', 'admin.leave-board.index', 'manage-employees', ['admin.leave-board.index', 'admin.leave-board.year']],
            ...($user->can('manage-employees') ? [] : [['Leave summary (whole year)', 'admin.leave-board.year', 'view-reports', 'admin.leave-board.*']]),
            ['Reports', 'admin.reports.index', 'view-reports', 'admin.reports.*'],
            ['Payroll export', 'admin.payroll.index', 'manage-employees', 'admin.payroll.*'],
            ['Corrections', 'admin.corrections.index', 'correct-attendance', ['admin.corrections.*', 'admin.days.show']],
        ],
        'Assets & Loans' => [
            ['Assets & Loans', 'admin.assets-loans', 'approve-loans', ['admin.assets-loans', 'admin.loan-requests.*', 'admin.loans.*']],
            ['Manage assets', 'admin.assets.index', 'manage-assets', ['admin.assets.*', 'admin.categories.*']],
        ],
        'People' => [
            ['Employees', 'admin.employees.index', 'manage-employees', 'admin.employees.*'],
            ['Departments', 'admin.departments.index', 'manage-employees', 'admin.departments.*'],
            ['Work schedules', 'admin.schedules.index', 'manage-employees', 'admin.schedules.*'],
            ['Holidays', 'admin.holidays.index', 'manage-employees', 'admin.holidays.*'],
        ],
        'Settings' => [
            ['Settings', 'admin.settings.edit', 'manage-settings', ['admin.settings.*', 'admin.leave-types.*', 'admin.leave-board.rules', 'admin.leave-reports.*', 'admin.sop-videos.*']],
            ['Privacy officer', 'admin.privacy.index', 'manage-settings', ['admin.privacy.*', 'admin.access-matrix']],
            ['GPS calibration', 'admin.gps-calibration', 'manage-settings', 'admin.gps-calibration*'],
            ['Liveness test lab', 'admin.liveness-lab', ['manage-settings', 'view-face-data'], 'admin.liveness-lab*'],
            ['Office QR code', 'admin.qr', 'manage-settings', 'admin.qr*'],
            ['Check photos', 'admin.photos.index', 'view-attendance-photos', ['admin.photos.*', 'admin.days.photos']],
            ['Logs and export', 'admin.logs.index', 'export-logs', ['admin.logs.*', 'admin.exports.*']],
        ],
    ];
    $groups = collect($groups)
        ->map(fn ($items) => collect($items)->filter(fn ($i) => collect((array) $i[2])->every(fn ($g) => $user->can($g)))->values())
        ->filter(fn ($items) => $items->isNotEmpty());
    $isActive = fn ($i) => request()->routeIs(...(array) $i[3]);
    $unread = $user->unreadNotifications()->count();
    $canAttend = $user->can('use-attendance');
@endphp

<nav x-data="{ open: false }" class="bg-white border-b border-gray-100">
    <!-- Primary Navigation Menu -->
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-16">
            <div class="flex">
                <!-- Logo -->
                <div class="shrink-0 flex items-center">
                    <a href="{{ route('dashboard') }}">
                        <x-application-logo class="block h-9 w-auto" />
                    </a>
                </div>

                <!-- Navigation Links -->
                <div class="hidden space-x-6 lg:-my-px lg:ms-8 lg:flex">
                    <x-nav-link :href="route('dashboard')" :active="request()->routeIs('dashboard')">
                        {{ __('Dashboard') }}
                    </x-nav-link>
                    @if ($canAttend)
                        <x-nav-link :href="route('attendance.show')" :active="request()->routeIs('attendance.show')">
                            {{ __('Check in') }}
                        </x-nav-link>
                    @endif
                    @can('review-attendance')
                        @php($reviewWaiting = app(\App\Services\ReviewService::class)->waitingCount())
                        <x-nav-link :href="route('admin.review.index')" :active="request()->routeIs('admin.review.*')">
                            {{ __('Review') }}
                            @if ($reviewWaiting)
                                <span class="ms-1 inline-flex items-center justify-center min-w-5 px-1.5 rounded-full bg-amber-500 text-white text-xs" aria-label="{{ $reviewWaiting }} waiting for review" data-testid="review-badge">{{ $reviewWaiting }}</span>
                            @endif
                        </x-nav-link>
                    @endcan
                    @foreach ($groups as $label => $items)
                        @php($groupActive = $items->contains($isActive))
                        <div class="flex items-center">
                            <x-dropdown align="left" width="w-56">
                                <x-slot name="trigger">
                                    <button type="button" class="inline-flex items-center h-16 px-1 border-b-2 text-sm leading-5 transition {{ $groupActive ? 'border-brand-500 font-semibold text-gray-900' : 'border-transparent font-medium text-gray-600 hover:text-gray-900 hover:border-gray-300' }}">
                                        {{ $label }}
                                        <svg class="ms-1 fill-current h-4 w-4" viewBox="0 0 20 20" aria-hidden="true"><path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                                    </button>
                                </x-slot>
                                <x-slot name="content">
                                    @foreach ($items as $i)
                                        <x-dropdown-link :href="route($i[1])" class="{{ $isActive($i) ? 'font-semibold text-gray-900 bg-gray-50' : '' }}">{{ $i[0] }}</x-dropdown-link>
                                    @endforeach
                                </x-slot>
                            </x-dropdown>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="flex items-center gap-1">
                <!-- Notifications -->
                <a href="{{ route('notifications.index') }}" class="relative inline-flex items-center justify-center min-h-[44px] min-w-[44px] rounded-md text-gray-500 hover:text-gray-700 hover:bg-gray-100"
                    aria-label="Notifications{{ $unread ? ", $unread unread" : '' }}" data-testid="notification-bell">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.4-1.4A2 2 0 0118 14.2V11a6 6 0 10-12 0v3.2a2 2 0 01-.6 1.4L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" /></svg>
                    @if ($unread)
                        <span class="absolute top-1 right-1 inline-flex items-center justify-center min-w-4 px-1 rounded-full bg-red-600 text-white text-[10px] leading-4" aria-hidden="true">{{ $unread > 9 ? '9+' : $unread }}</span>
                    @endif
                </a>

                <!-- Settings Dropdown -->
                <div class="hidden lg:flex lg:items-center lg:ms-2">
                    <x-dropdown align="right" width="48">
                        <x-slot name="trigger">
                            <button class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-500 bg-white hover:text-gray-700 focus:outline-none transition ease-in-out duration-150">
                                <div>{{ $user->name }}</div>

                                <div class="ms-1">
                                    <svg class="fill-current h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                    </svg>
                                </div>
                            </button>
                        </x-slot>

                        <x-slot name="content">
                            <x-dropdown-link :href="route('profile.edit')">
                                {{ __('Profile') }}
                            </x-dropdown-link>
                            <x-dropdown-link :href="route('privacy.show')">Privacy</x-dropdown-link>

                            <!-- Authentication -->
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf

                                <x-dropdown-link :href="route('logout')"
                                        data-submit-form>
                                    {{ __('Log Out') }}
                                </x-dropdown-link>
                            </form>
                        </x-slot>
                    </x-dropdown>
                </div>

                <!-- Hamburger -->
                <div class="-me-2 flex items-center lg:hidden">
                    <button @click="open = ! open" aria-label="Menu" :aria-expanded="open.toString()" class="inline-flex items-center justify-center min-h-[44px] min-w-[44px] p-2 rounded-md text-gray-400 hover:text-gray-500 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 focus:text-gray-500 transition duration-150 ease-in-out">
                        <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                            <path :class="{'hidden': open, 'inline-flex': ! open }" class="inline-flex" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                            <path :class="{'hidden': ! open, 'inline-flex': open }" class="hidden" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Responsive Navigation Menu -->
    <div :class="{'block': open, 'hidden': ! open}" class="hidden lg:hidden">
        <div class="pt-2 pb-3 space-y-1">
            <x-responsive-nav-link :href="route('dashboard')" :active="request()->routeIs('dashboard')">
                {{ __('Dashboard') }}
            </x-responsive-nav-link>
            @if ($canAttend)
                <x-responsive-nav-link :href="route('attendance.show')" :active="request()->routeIs('attendance.show')">
                    {{ __('Check in / Check out') }}
                </x-responsive-nav-link>
            @endif
            @can('review-attendance')
                <x-responsive-nav-link :href="route('admin.review.index')" :active="request()->routeIs('admin.review.*')">
                    {{ __('Review') }}@if ($reviewWaiting ?? 0) ({{ $reviewWaiting }})@endif
                </x-responsive-nav-link>
            @endcan
            @foreach ($groups as $label => $items)
                <div class="px-4 pt-3 text-xs font-semibold uppercase tracking-wide text-gray-400">{{ $label }}</div>
                @foreach ($items as $i)
                    <x-responsive-nav-link :href="route($i[1])" :active="$isActive($i)">{{ $i[0] }}</x-responsive-nav-link>
                @endforeach
            @endforeach
        </div>

        <!-- Responsive Settings Options -->
        <div class="pt-4 pb-1 border-t border-gray-200">
            <div class="px-4">
                <div class="font-medium text-base text-gray-800">{{ $user->name }}</div>
                <div class="font-medium text-sm text-gray-500">{{ $user->email }}</div>
            </div>

            <div class="mt-3 space-y-1">
                <x-responsive-nav-link :href="route('profile.edit')">
                    {{ __('Profile') }}
                </x-responsive-nav-link>
                <x-responsive-nav-link :href="route('privacy.show')">Privacy</x-responsive-nav-link>

                <!-- Authentication -->
                <form method="POST" action="{{ route('logout') }}">
                    @csrf

                    <x-responsive-nav-link :href="route('logout')"
                            data-submit-form>
                        {{ __('Log Out') }}
                    </x-responsive-nav-link>
                </form>
            </div>
        </div>
    </div>
</nav>

{{-- Phone bottom bar for staff: the everyday pages one tap away. --}}
@if ($canAttend)
    <nav class="sm:hidden fixed bottom-0 inset-x-0 z-40 bg-white border-t border-gray-200 grid grid-cols-4 text-xs pb-[env(safe-area-inset-bottom)]" aria-label="Quick links" data-testid="bottom-bar">
        @foreach ([['Check in', 'attendance.show', 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
                   ['My attendance', 'attendance.mine', 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z'],
                   ['Loans', 'loans.mine', 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4'],
                   ['Profile', 'profile.edit', 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z']] as [$label, $route, $icon])
            @php($on = request()->routeIs($route))
            <a href="{{ route($route) }}" class="flex flex-col items-center gap-0.5 py-2 min-h-[56px] {{ $on ? 'text-brand-600 font-semibold' : 'text-gray-500' }}" @if ($on) aria-current="page" @endif>
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}" /></svg>
                {{ $label }}
            </a>
        @endforeach
    </nav>
@endif
