<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Departments</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin._people-tabs')
            <x-flash :show-errors="false" />

            <form method="POST" action="{{ route('admin.departments.store') }}" class="bg-white shadow rounded-xl p-4 flex gap-2">
                @csrf
                <input name="name" aria-label="New department name" placeholder="New department name" class="flex-1 rounded-lg border-gray-300" required>
                <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Add</button>
            </form>
            <x-input-error :messages="$errors->get('name')" />

            <div class="bg-white shadow rounded-xl divide-y">
                @forelse ($departments as $d)
                    <div class="px-4 py-3 flex justify-between text-sm">
                        <span>{{ $d->name }}</span>
                        <span class="text-gray-500">{{ $d->users_count }} employees</span>
                    </div>
                @empty
                    <p class="empty-state">No departments yet. Add the first one above.</p>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
