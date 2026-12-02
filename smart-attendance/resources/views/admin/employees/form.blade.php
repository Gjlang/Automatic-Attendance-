<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ $employee->exists ? 'Edit employee' : 'Add employee' }}
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            <form method="POST"
                action="{{ $employee->exists ? route('admin.employees.update', $employee) : route('admin.employees.store') }}"
                class="bg-white shadow rounded-xl p-6 space-y-4">
                @csrf
                @if ($employee->exists) @method('PUT') @endif

                @php
                    $field = 'mt-1 block w-full rounded-lg border-gray-300';
                @endphp

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="text-sm font-medium">Name</label>
                        <input name="name" value="{{ old('name', $employee->name) }}" class="{{ $field }}" required>
                        <x-input-error :messages="$errors->get('name')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Employee ID</label>
                        <input name="employee_id" value="{{ old('employee_id', $employee->employee_id) }}" class="{{ $field }}" required>
                        <x-input-error :messages="$errors->get('employee_id')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Email</label>
                        <input type="email" name="email" value="{{ old('email', $employee->email) }}" class="{{ $field }}" required>
                        <x-input-error :messages="$errors->get('email')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Position</label>
                        <input name="position" value="{{ old('position', $employee->position) }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Department</label>
                        <select name="department_id" class="{{ $field }}">
                            <option value="">-</option>
                            @foreach ($departments as $d)
                                <option value="{{ $d->id }}" @selected(old('department_id', $employee->department_id) == $d->id)>{{ $d->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-medium">Work schedule</label>
                        <select name="work_schedule_id" class="{{ $field }}">
                            <option value="">Default schedule</option>
                            @foreach ($schedules as $s)
                                <option value="{{ $s->id }}" @selected(old('work_schedule_id', $employee->work_schedule_id) == $s->id)>
                                    {{ $s->name }} ({{ substr($s->start_time, 0, 5) }}-{{ substr($s->end_time, 0, 5) }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-medium">Role</label>
                        <select name="role" class="{{ $field }}">
                            @foreach ($roles as $r)
                                <option value="{{ $r }}" @selected(old('role', $currentRole) === $r)>{{ $r }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('role')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Status</label>
                        <select name="status" class="{{ $field }}">
                            <option value="active" @selected(old('status', $employee->status) === 'active')>Active</option>
                            <option value="inactive" @selected(old('status', $employee->status) === 'inactive')>Inactive (cannot check in)</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="text-sm font-medium">
                        Password {{ $employee->exists ? '(leave empty to keep the current one)' : '' }}
                    </label>
                    <input type="password" name="password" class="{{ $field }}" autocomplete="new-password" {{ $employee->exists ? '' : 'required' }}>
                    <x-input-error :messages="$errors->get('password')" class="mt-1" />
                </div>

                @if ($employee->exists)
                    <div>
                        <label class="text-sm font-medium">Reason for change (saved in the audit log, required when changing status)</label>
                        <input name="reason" value="{{ old('reason') }}" class="{{ $field }}">
                        <x-input-error :messages="$errors->get('reason')" class="mt-1" />
                    </div>
                @endif

                <div class="flex justify-end gap-3">
                    <a href="{{ route('admin.employees.index') }}" class="px-4 py-2 text-gray-600">Cancel</a>
                    <button class="px-5 py-2 bg-indigo-600 text-white rounded-lg">Save</button>
                </div>
            </form>

            @if ($employee->exists)
                @include('admin.employees.partials.details')
            @endif
        </div>
    </div>
</x-app-layout>
