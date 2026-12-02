<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Departments</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif

            <form method="POST" action="{{ route('admin.departments.store') }}" class="bg-white shadow rounded-xl p-4 flex gap-2">
                @csrf
                <input name="name" placeholder="New department name" class="flex-1 rounded-lg border-gray-300" required>
                <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Add</button>
            </form>
            <x-input-error :messages="$errors->get('name')" />

            <div class="bg-white shadow rounded-xl divide-y">
                @foreach ($departments as $d)
                    <div class="px-4 py-3 flex justify-between text-sm">
                        <span>{{ $d->name }}</span>
                        <span class="text-gray-500">{{ $d->users_count }} employees</span>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</x-app-layout>
