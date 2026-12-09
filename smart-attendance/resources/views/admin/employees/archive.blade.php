<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Delete (archive) employee</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <div class="bg-white shadow rounded-xl p-6 space-y-4">
                <div>
                    <div class="font-medium">{{ $employee->name }}</div>
                    <div class="text-gray-500 text-sm">{{ $employee->email }} &middot; {{ $employee->employee_id }} &middot; {{ $employee->department?->name ?? '-' }}</div>
                </div>

                <p class="text-sm text-gray-600">
                    Use this for someone who has left. {{ $employee->name }} will no longer be able to log in, scan or borrow, and will
                    disappear from employee lists, pickers and new reports. Nothing is deleted: attendance, loans, leave and face data
                    are kept, and old months' reports still include them up to today. A Super Admin can restore the account
                    from "Archived employees".
                </p>

                @if ($blocker)
                    <div class="bg-amber-50 text-amber-800 rounded-lg p-3 text-sm">{{ $blocker }}</div>
                    <a href="{{ route('admin.employees.index') }}" class="inline-block px-4 py-2 bg-white border rounded-lg text-sm">Back</a>
                @else
                    <form method="POST" action="{{ route('admin.employees.archive.store', $employee) }}" class="space-y-4">
                        @csrf
                        <label class="block text-sm">
                            <span class="text-gray-600">Reason (optional, saved in the audit log)</span>
                            <input type="text" name="reason" maxlength="500" value="{{ old('reason') }}" class="mt-1 block w-full rounded-lg border-gray-300"
                                placeholder="e.g. Resigned, last day 30 Nov">
                        </label>
                        <div class="flex gap-2">
                            <button class="px-4 py-2 bg-red-600 text-white rounded-lg text-sm">Delete (archive) {{ $employee->name }}</button>
                            <a href="{{ route('admin.employees.index') }}" class="px-4 py-2 bg-white border rounded-lg text-sm">Cancel</a>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
