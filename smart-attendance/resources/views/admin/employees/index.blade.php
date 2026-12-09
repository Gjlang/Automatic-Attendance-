<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Employees</h2>
            <div class="flex gap-2">
                @if (auth()->user()->hasRole('Super Admin'))
                    <a href="{{ route('admin.employees.archived') }}" class="px-4 py-2 bg-white border rounded-lg text-sm">Archived employees</a>
                @endif
                <a href="{{ route('admin.employees.import') }}" class="px-4 py-2 bg-white border rounded-lg text-sm">Import CSV</a>
                <a href="{{ route('admin.employees.create') }}" class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Add employee</a>
            </div>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif

            <form method="GET" class="flex gap-2">
                <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name, email or employee ID"
                    class="flex-1 rounded-lg border-gray-300">
                <button class="px-4 py-2 bg-gray-800 text-white rounded-lg text-sm">Search</button>
            </form>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-500">
                        <tr>
                            <th class="px-4 py-3">ID</th>
                            <th class="px-4 py-3">Name</th>
                            <th class="px-4 py-3">Department</th>
                            <th class="px-4 py-3">Role</th>
                            <th class="px-4 py-3">Status</th>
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
                                <td class="px-4 py-3">{{ $employee->roles->pluck('name')->join(', ') ?: '-' }}</td>
                                <td class="px-4 py-3">
                                    <span class="px-2 py-1 rounded-full text-xs {{ $employee->status === 'active' ? 'bg-green-100 text-green-800' : 'bg-gray-200 text-gray-700' }}">
                                        {{ $employee->status }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <a class="text-indigo-600" href="{{ route('admin.employees.edit', $employee) }}">Edit</a>
                                    @if (auth()->user()->hasRole('Super Admin') && $employee->id !== auth()->id())
                                        <a class="text-red-600 ml-4" href="{{ route('admin.employees.archive', $employee) }}">Delete</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-6 text-center text-gray-500">No employees found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $employees->links() }}
        </div>
    </div>
</x-app-layout>
