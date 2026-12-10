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
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            @php
                $sel = 'rounded-lg border-gray-300 text-sm';
                // Column header link: click to sort, click again to reverse. Keeps the filters.
                $sortLink = fn ($key) => request()->fullUrlWithQuery(['sort' => $key, 'page' => null,
                    'dir' => request('sort', 'name') === $key && request('dir', 'asc') === 'asc' ? 'desc' : 'asc']);
                $arrow = fn ($key) => request('sort', 'name') === $key ? (request('dir', 'asc') === 'asc' ? ' ▲' : ' ▼') : '';
                $me = auth()->user();
            @endphp
            <form method="GET" class="flex flex-wrap gap-2">
                <input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">
                <input type="search" name="q" value="{{ request('q') }}" placeholder="Search name, email or employee ID" aria-label="Search"
                    class="flex-1 min-w-[12rem] rounded-lg border-gray-300">
                <select name="department_id" class="{{ $sel }}" aria-label="Department">
                    <option value="">All departments</option>
                    @foreach ($departments as $d) <option value="{{ $d->id }}" @selected((string) request('department_id') === (string) $d->id)>{{ $d->name }}</option> @endforeach
                </select>
                <select name="role" class="{{ $sel }}" aria-label="Role">
                    <option value="">All roles</option>
                    @foreach ($roles as $r) <option value="{{ $r }}" @selected(request('role') === $r)>{{ $r }}</option> @endforeach
                </select>
                <select name="status" class="{{ $sel }}" aria-label="Status">
                    <option value="">Active and inactive</option>
                    <option value="active" @selected(request('status') === 'active')>Active</option>
                    <option value="inactive" @selected(request('status') === 'inactive')>Inactive</option>
                </select>
                <button class="px-4 py-2 bg-gray-800 text-white rounded-lg text-sm">Filter</button>
                <a href="{{ route('admin.employees.export', request()->query()) }}" class="px-4 py-2 bg-white border rounded-lg text-sm">Export CSV</a>
            </form>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-500">
                        <tr>
                            <th class="px-4 py-3"><a href="{{ $sortLink('employee_id') }}" class="hover:text-gray-900">ID{{ $arrow('employee_id') }}</a></th>
                            <th class="px-4 py-3"><a href="{{ $sortLink('name') }}" class="hover:text-gray-900">Name{{ $arrow('name') }}</a></th>
                            <th class="px-4 py-3"><a href="{{ $sortLink('department') }}" class="hover:text-gray-900">Department{{ $arrow('department') }}</a></th>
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
                                <td class="px-4 py-3"><x-status-badge :status="$employee->status" /></td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    <a class="text-indigo-600" href="{{ route('admin.employees.attendance', $employee) }}">Attendance</a>
                                    <a class="text-indigo-600 ml-4" href="{{ route('admin.employees.edit', $employee) }}">Edit</a>
                                    @if (! $employee->is($me) && (! $employee->hasRole('Super Admin') || $me->hasRole('Super Admin')))
                                        @php($to = $employee->status === 'active' ? 'inactive' : 'active')
                                        {{-- The reason is required for the audit log: asked in a prompt, cancel = nothing sent. --}}
                                        <form method="POST" action="{{ route('admin.employees.status', $employee) }}" class="inline"
                                            onsubmit="const r = prompt(@js(($to === 'inactive' ? 'Deactivate ' : 'Reactivate ').$employee->name.'? Reason (saved in the audit log):')); if (!r || r.trim().length < 3) return false; this.reason.value = r;">
                                            @csrf
                                            <input type="hidden" name="status" value="{{ $to }}"><input type="hidden" name="reason">
                                            <button class="ml-4 {{ $to === 'inactive' ? 'text-amber-700' : 'text-green-700' }}">{{ $to === 'inactive' ? 'Deactivate' : 'Reactivate' }}</button>
                                        </form>
                                    @endif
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
