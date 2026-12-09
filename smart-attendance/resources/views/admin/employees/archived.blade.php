<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Archived employees</h2>
            <a href="{{ route('admin.employees.index') }}" class="px-4 py-2 bg-white border rounded-lg text-sm">Employees</a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-500">
                        <tr>
                            <th class="px-4 py-3">ID</th>
                            <th class="px-4 py-3">Name</th>
                            <th class="px-4 py-3">Department</th>
                            <th class="px-4 py-3">Archived</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($employees as $employee)
                            <tr>
                                <td class="px-4 py-3">{{ $employee->employee_id }}</td>
                                <td class="px-4 py-3">
                                    <div class="font-medium">{{ $employee->name }}</div>
                                    <div class="text-gray-500">{{ $employee->email }}</div>
                                </td>
                                <td class="px-4 py-3">{{ $employee->department?->name ?? '-' }}</td>
                                <td class="px-4 py-3">{{ $employee->archived_at->format('d M Y H:i') }}</td>
                                <td class="px-4 py-3 text-right">
                                    <form method="POST" action="{{ route('admin.employees.restore', $employee) }}">
                                        @csrf
                                        <button class="text-indigo-600">Restore</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-gray-500">No archived employees.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $employees->links() }}
        </div>
    </div>
</x-app-layout>
