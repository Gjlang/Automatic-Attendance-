<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ config('app.name') }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @can('use-attendance')
                    <a href="{{ route('attendance.show') }}" class="block bg-indigo-600 text-white rounded-xl p-6 shadow hover:bg-indigo-700">
                        <div class="text-lg font-semibold">Check in / Check out</div>
                        <div class="text-sm opacity-90 mt-1">Same page for morning and evening.</div>
                    </a>
                    <a href="{{ route('corrections.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Correction requests @if (auth()->user()->unreadNotifications()->count()) <span class="ml-1 px-2 rounded-full bg-indigo-600 text-white text-xs">new</span> @endif</div>
                        <div class="text-sm text-gray-500 mt-1">Forgot to scan? Ask HR to fix it.</div>
                    </a>
                    <a href="{{ route('attendance.mine') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">My attendance</div>
                        <div class="text-sm text-gray-500 mt-1">This month: calendar, times and totals.</div>
                    </a>
                @endcan
                @can('view-all-attendance')
                    <a href="{{ route('admin.attendance.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Attendance dashboard</div>
                        <div class="text-sm text-gray-500 mt-1">Today's overview, all employees, charts.</div>
                    </a>
                @endcan
                @can('review-attendance')
                    <a href="{{ route('admin.review.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Review queue</div>
                        <div class="text-sm text-gray-500 mt-1">Rejected, pending and flagged scans.</div>
                    </a>
                @endcan
                @can('view-attendance-photos')
                    <a href="{{ route('admin.photos.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Check photos</div>
                        <div class="text-sm text-gray-500 mt-1">Compare each scan selfie with the registered face.</div>
                    </a>
                @endcan
                @can('manage-employees')
                    <a href="{{ route('admin.employees.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Employees</div>
                        <div class="text-sm text-gray-500 mt-1">Add and manage accounts and roles.</div>
                    </a>
                    <a href="{{ route('admin.departments.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Departments</div>
                    </a>
                    <a href="{{ route('admin.schedules.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Work schedules</div>
                        <div class="text-sm text-gray-500 mt-1">Start, end and grace minutes.</div>
                    </a>
                    <a href="{{ route('admin.holidays.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Holidays</div>
                        <div class="text-sm text-gray-500 mt-1">Public and company holidays.</div>
                    </a>
                    <a href="{{ route('admin.leaves.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Leave records</div>
                        <div class="text-sm text-gray-500 mt-1">Record, approve, reject or cancel leave.</div>
                    </a>
                @endcan
                <a href="{{ route('privacy.show') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                    <div class="font-semibold">Privacy</div>
                    <div class="text-sm text-gray-500 mt-1">What is collected, how long it is kept, download your data.</div>
                </a>
                @can('manage-settings')
                    <a href="{{ route('admin.privacy.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Privacy officer</div>
                        <div class="text-sm text-gray-500 mt-1">Requests, legal holds, retention, who can see what.</div>
                    </a>
                    <a href="{{ route('admin.settings.edit') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Settings</div>
                        <div class="text-sm text-gray-500 mt-1">Check-out strictness, GPS values, windows.</div>
                    </a>
                    <a href="{{ route('admin.gps-calibration') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">GPS calibration</div>
                        <div class="text-sm text-gray-500 mt-1">Measure GPS at the office and set radius.</div>
                    </a>
                    @can('view-face-data')
                        <a href="{{ route('admin.liveness-lab') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                            <div class="font-semibold">Liveness test lab</div>
                            <div class="text-sm text-gray-500 mt-1">Compare live face, photo and screen scores.</div>
                        </a>
                    @endcan
                    <a href="{{ route('admin.qr') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Office QR code</div>
                        <div class="text-sm text-gray-500 mt-1">Print once and put it at the entrance.</div>
                    </a>
                @endcan
                @can('export-logs')
                    <a href="{{ route('admin.logs.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Logs and export</div>
                        <div class="text-sm text-gray-500 mt-1">Every log, searchable, exportable as one workbook.</div>
                    </a>
                @endcan
                @can('view-reports')
                    <a href="{{ route('admin.reports.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Reports</div>
                        <div class="text-sm text-gray-500 mt-1">Attendance, late, absences, hours, verification failures.</div>
                    </a>
                @endcan
                @can('correct-attendance')
                    <a href="{{ route('admin.corrections.index') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Corrections</div>
                        <div class="text-sm text-gray-500 mt-1">Employee requests and authorised absences.</div>
                    </a>
                @endcan
            </div>

        </div>
    </div>
</x-app-layout>
