<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Manage assets</h2>
            <div class="flex flex-wrap gap-2 text-sm">
                <a href="{{ route('admin.categories.index') }}" class="px-3 py-2 bg-white border rounded-lg">Categories</a>
                <a href="{{ route('admin.assets.import') }}" class="px-3 py-2 bg-white border rounded-lg">Import CSV</a>
                <a href="{{ route('admin.assets.create') }}" class="px-3 py-2 bg-indigo-600 text-white rounded-lg">Add asset</a>
            </div>
        </div>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <form method="GET" class="bg-white shadow rounded-xl p-4 flex flex-wrap gap-2">
                <input name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search code, name, location, number" class="{{ $field }} flex-1 min-w-[12rem]" aria-label="Search">
                <select name="category" class="{{ $field }}" aria-label="Category">
                    <option value="">All categories</option>
                    @foreach ($categories as $c)
                        <option value="{{ $c->id }}" @selected(($filters['category'] ?? null) == $c->id)>{{ $c->name }}</option>
                    @endforeach
                </select>
                <select name="state" class="{{ $field }}" aria-label="Active or inactive">
                    <option value="">Active and inactive</option>
                    <option value="active" @selected(($filters['state'] ?? null) === 'active')>Active</option>
                    <option value="inactive" @selected(($filters['state'] ?? null) === 'inactive')>Inactive</option>
                </select>
                <button class="px-4 py-2 bg-gray-800 text-white rounded-lg text-sm">Filter</button>
            </form>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-600">
                        <tr><th class="p-3">Code</th><th class="p-3">Name</th><th class="p-3">Category</th><th class="p-3">Location</th><th class="p-3">Number</th><th class="p-3">Status</th><th class="p-3"><span class="sr-only">Actions</span></th></tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($assets as $asset)
                            <tr @class(['text-gray-400' => ! $asset->is_active])>
                                <td class="p-3 font-medium">{{ $asset->code }}</td>
                                <td class="p-3"><a href="{{ route('assets.show', $asset) }}" class="hover:underline">{{ $asset->name }}</a></td>
                                <td class="p-3">{{ $asset->category->name }}</td>
                                <td class="p-3">{{ $asset->location }}</td>
                                <td class="p-3">{{ $asset->asset_number }}</td>
                                <td class="p-3">
                                    @if ($asset->is_active)
                                        <x-asset-status :status="$asset->status()" />
                                    @else
                                        <span class="text-xs">Inactive</span>
                                    @endif
                                </td>
                                <td class="p-3 whitespace-nowrap text-right space-x-2">
                                    <a href="{{ route('admin.assets.edit', $asset) }}" class="text-indigo-600">Edit</a>
                                    <form method="POST" action="{{ route('admin.assets.destroy', $asset) }}" class="inline"
                                          onsubmit="return confirm('{{ $asset->loans_count ? 'This asset has loan history, so it will be deactivated instead.' : 'Delete this asset?' }}')">
                                        @csrf @method('DELETE')
                                        <button class="text-red-600">{{ $asset->loans_count ? 'Deactivate' : 'Delete' }}</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="p-6 text-center text-gray-500">No assets match.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $assets->links() }}
        </div>
    </div>
</x-app-layout>
