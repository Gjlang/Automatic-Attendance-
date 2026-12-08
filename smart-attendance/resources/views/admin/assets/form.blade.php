<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $asset->exists ? 'Edit '.$asset->code : 'Add asset' }}</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <form method="POST" action="{{ $asset->exists ? route('admin.assets.update', $asset) : route('admin.assets.store') }}" class="bg-white shadow rounded-xl p-4 space-y-4">
                @csrf
                @if ($asset->exists) @method('PUT') @endif
                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <x-input-label for="code" value="Code (e.g. L07)" />
                        <x-text-input id="code" name="code" value="{{ old('code', $asset->code) }}" class="mt-1 block w-full" required maxlength="20" />
                    </div>
                    <div>
                        <x-input-label for="category_id" value="Category" />
                        <select id="category_id" name="category_id" class="mt-1 block w-full rounded-md border-gray-300" required>
                            @foreach ($categories as $c)
                                <option value="{{ $c->id }}" @selected(old('category_id', $asset->category_id) == $c->id)>{{ $c->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div>
                    <x-input-label for="name" value="Name" />
                    <x-text-input id="name" name="name" value="{{ old('name', $asset->name) }}" class="mt-1 block w-full" required />
                </div>
                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <x-input-label for="location" value="Location / holder (optional)" />
                        <x-text-input id="location" name="location" value="{{ old('location', $asset->location) }}" class="mt-1 block w-full" />
                    </div>
                    <div>
                        <x-input-label for="asset_number" value="Number, e.g. phone (optional)" />
                        <x-text-input id="asset_number" name="asset_number" value="{{ old('asset_number', $asset->asset_number) }}" class="mt-1 block w-full" inputmode="numeric" />
                    </div>
                    <div>
                        <x-input-label for="price" value="Price in RM (optional)" />
                        <x-text-input id="price" name="price" type="number" step="0.01" min="0" value="{{ old('price', $asset->price) }}" class="mt-1 block w-full" inputmode="decimal" />
                        <x-input-error :messages="$errors->get('price')" class="mt-1" />
                    </div>
                </div>
                <div>
                    <x-input-label for="notes" value="Notes (optional)" />
                    <textarea id="notes" name="notes" rows="3" class="mt-1 block w-full rounded-md border-gray-300">{{ old('notes', $asset->notes) }}</textarea>
                </div>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="is_active" value="1" class="rounded" @checked(old('is_active', $asset->is_active))>
                    Active (can be borrowed)
                </label>
                <div class="flex gap-3 items-center">
                    <x-primary-button>Save</x-primary-button>
                    <a href="{{ route('admin.assets.index') }}" class="text-sm text-gray-600">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
