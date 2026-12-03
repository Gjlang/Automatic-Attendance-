<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Assets</h2>
            <div class="flex gap-2 text-sm">
                <a href="{{ route('loans.mine') }}" class="px-3 py-2 bg-white border rounded-lg">My loans</a>
                <a href="{{ route('borrow.create') }}" class="px-3 py-2 bg-indigo-600 text-white rounded-lg">Borrow</a>
            </div>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <form method="GET" class="bg-white shadow rounded-xl p-4 flex flex-wrap gap-2">
                <label class="sr-only" for="q">Search</label>
                <input id="q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search code, name or location" class="rounded-lg border-gray-300 text-sm flex-1 min-w-[12rem]">
                <label class="sr-only" for="category">Category</label>
                <select id="category" name="category" class="rounded-lg border-gray-300 text-sm">
                    <option value="">All categories</option>
                    @foreach ($categories as $c)
                        <option value="{{ $c->id }}" @selected(($filters['category'] ?? null) == $c->id)>{{ $c->name }}</option>
                    @endforeach
                </select>
                <button class="px-4 py-2 bg-gray-800 text-white rounded-lg text-sm">Filter</button>
            </form>

            <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @forelse ($assets as $asset)
                    <a href="{{ route('assets.show', $asset) }}" class="block bg-white shadow rounded-xl p-4 hover:bg-gray-50">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="text-xs text-gray-500">{{ $asset->code }} · {{ $asset->category->name }}</div>
                                <div class="font-medium">{{ $asset->name }}</div>
                            </div>
                            <x-asset-status :status="$asset->status()" />
                        </div>
                        @if ($asset->location)
                            <div class="text-sm text-gray-500 mt-2">{{ $asset->location }}</div>
                        @endif
                    </a>
                @empty
                    <div class="sm:col-span-2 lg:col-span-3 bg-white shadow rounded-xl p-6 text-center text-sm text-gray-500">No assets match.</div>
                @endforelse
            </div>

            {{ $assets->links() }}
        </div>
    </div>
</x-app-layout>
