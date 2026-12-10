<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Asset categories</h2>
            <a href="{{ route('admin.assets.index') }}" class="text-sm text-indigo-600">Assets</a>
        </div>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <form method="POST" action="{{ route('admin.categories.store') }}" class="bg-white shadow rounded-xl p-4 flex gap-2">
                @csrf
                <input name="name" placeholder="New category" class="{{ $field }} flex-1" required aria-label="New category">
                <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Add</button>
            </form>

            <div class="bg-white shadow rounded-xl divide-y">
                @forelse ($categories as $c)
                    <form method="POST" action="{{ route('admin.categories.update', $c) }}" class="p-4 flex flex-wrap items-center gap-2">
                        @csrf @method('PUT')
                        <input name="name" value="{{ $c->name }}" class="{{ $field }} flex-1" required aria-label="Name of {{ $c->name }}">
                        <span class="text-sm text-gray-500">{{ $c->assets_count }} assets</span>
                        <button class="px-3 py-2 bg-gray-800 text-white rounded-lg text-sm">Rename</button>
                    </form>
                @empty
                    <p class="empty-state">No categories yet. Add one above to group your assets.</p>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
