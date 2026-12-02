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
                @endcan
                @can('manage-settings')
                    <a href="{{ route('admin.settings.edit') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Settings</div>
                        <div class="text-sm text-gray-500 mt-1">Check-out strictness, GPS values, windows.</div>
                    </a>
                    <a href="{{ route('admin.qr') }}" class="block bg-white rounded-xl p-6 shadow hover:bg-gray-50">
                        <div class="font-semibold">Office QR code</div>
                        <div class="text-sm text-gray-500 mt-1">Print once and put it at the entrance.</div>
                    </a>
                @endcan
            </div>
            <p class="text-xs text-gray-400 mt-6">Admin dashboard, reports and log export arrive in Phases 6-7.</p>
        </div>
    </div>
</x-app-layout>
