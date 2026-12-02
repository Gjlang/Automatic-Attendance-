<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Who can see what</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <p class="text-sm text-gray-600">Live from the database: roles and their permissions. Every cell is checked by an automated test.</p>
            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <caption class="sr-only">Permissions per role</caption>
                    <thead class="bg-gray-50 text-left text-gray-600">
                        <tr>
                            <th class="px-3 py-2">Permission</th>
                            <th class="px-3 py-2">What it allows</th>
                            @foreach ($roles as $role) <th class="px-3 py-2 text-center whitespace-nowrap">{{ $role->name }}</th> @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @foreach ($permissions as $permission)
                            <tr>
                                <td class="px-3 py-2 font-mono text-xs">{{ $permission }}</td>
                                <td class="px-3 py-2 text-gray-600">{{ $help[$permission] ?? '' }}</td>
                                @foreach ($roles as $role)
                                    @php($has = $role->permissions->contains('name', $permission))
                                    <td class="px-3 py-2 text-center" data-cell="{{ $role->name }}|{{ $permission }}|{{ $has ? 'yes' : 'no' }}">
                                        <span class="{{ $has ? 'text-green-600' : 'text-gray-300' }}" aria-hidden="true">{{ $has ? '✓' : '–' }}</span>
                                        <span class="sr-only">{{ $has ? 'yes' : 'no' }}</span>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-gray-500">HR's access to attendance photos is a toggle (ATTENDANCE_HR_CAN_VIEW_PHOTOS). Nobody can view a face template: there is no screen or export for it.</p>
        </div>
    </div>
</x-app-layout>
