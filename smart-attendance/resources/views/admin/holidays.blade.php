<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Holidays {{ $year }}</h2>
            <div class="flex gap-3 text-sm">
                <a href="?year={{ $year - 1 }}" class="text-indigo-600">&larr; {{ $year - 1 }}</a>
                <a href="?year={{ $year + 1 }}" class="text-indigo-600">{{ $year + 1 }} &rarr;</a>
            </div>
        </div>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('admin.holidays.store') }}" class="bg-white shadow rounded-xl p-4 grid sm:grid-cols-4 gap-2">
                @csrf
                <label class="sr-only" for="new-date">Date</label>
                <input id="new-date" type="date" name="date" class="{{ $field }}" required>
                <label class="sr-only" for="new-name">Name</label>
                <input id="new-name" name="name" placeholder="Holiday name" class="{{ $field }}" required>
                <label class="sr-only" for="new-dept">Applies to</label>
                <select id="new-dept" name="department_id" class="{{ $field }}">
                    <option value="">All departments</option>
                    @foreach ($departments as $d)
                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                    @endforeach
                </select>
                <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Add holiday</button>
            </form>

            <div class="bg-white shadow rounded-xl divide-y">
                @forelse ($holidays as $h)
                    <div class="p-4 space-y-2" x-data="{ edit: false }">
                        <div class="flex flex-wrap items-center gap-3 text-sm">
                            <span class="font-medium w-28">{{ $h->date->format('D d M') }}</span>
                            <span class="flex-1">{{ $h->name }}</span>
                            <span class="text-gray-500">{{ $h->department?->name ?? 'All departments' }}</span>
                            <button type="button" @click="edit = !edit" class="text-indigo-600">Edit</button>
                        </div>
                        <div x-show="edit" x-cloak class="grid gap-2">
                            <form method="POST" action="{{ route('admin.holidays.update', $h) }}" class="grid sm:grid-cols-5 gap-2">
                                @csrf @method('PUT')
                                <input type="date" name="date" value="{{ $h->date->toDateString() }}" class="{{ $field }}" required aria-label="Date">
                                <input name="name" value="{{ $h->name }}" class="{{ $field }}" required aria-label="Name">
                                <select name="department_id" class="{{ $field }}" aria-label="Applies to">
                                    <option value="">All departments</option>
                                    @foreach ($departments as $d)
                                        <option value="{{ $d->id }}" @selected($h->department_id === $d->id)>{{ $d->name }}</option>
                                    @endforeach
                                </select>
                                <input name="reason" placeholder="Reason for change" class="{{ $field }}" aria-label="Reason for change">
                                <button class="px-3 py-2 bg-gray-800 text-white rounded-lg text-sm">Save</button>
                            </form>
                            <form method="POST" action="{{ route('admin.holidays.destroy', $h) }}" class="flex gap-2">
                                @csrf @method('DELETE')
                                <input name="reason" placeholder="Reason for removing (required)" class="{{ $field }} flex-1" required aria-label="Reason for removing">
                                <button class="px-3 py-2 bg-red-600 text-white rounded-lg text-sm">Remove</button>
                            </form>
                        </div>
                    </div>
                @empty
                    <div class="p-6 text-center text-sm text-gray-500">No holidays in {{ $year }}.</div>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
