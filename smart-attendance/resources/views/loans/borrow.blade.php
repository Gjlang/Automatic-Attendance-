<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Borrow assets</h2>
    </x-slot>

    @php($picked = old('asset_ids', $selected))

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <form method="POST" action="{{ route('borrow.store') }}" class="space-y-4"
                  x-data="{ count: {{ count($picked) }}, max: {{ $max }} }">
                @csrf
                <div class="bg-white shadow rounded-xl p-4 grid sm:grid-cols-2 gap-3">
                    <div>
                        <x-input-label for="date_out" value="Date Out" />
                        <x-text-input id="date_out" type="date" name="date_out" min="{{ today()->toDateString() }}"
                                      value="{{ old('date_out', today()->toDateString()) }}" class="mt-1 block w-full" required />
                    </div>
                    <div>
                        <x-input-label for="expected_return" value="Expected Return" />
                        <x-text-input id="expected_return" type="date" name="expected_return" min="{{ today()->toDateString() }}"
                                      value="{{ old('expected_return') }}" class="mt-1 block w-full" required />
                    </div>
                </div>

                <fieldset class="bg-white shadow rounded-xl p-4 space-y-4">
                    <legend class="sr-only">Assets</legend>
                    <p class="text-sm text-gray-600">Choose 1 to {{ $max }} assets (<span x-text="count"></span> chosen). You can hold at most {{ $max }} items at the same time.</p>
                    @foreach ($assets as $category => $items)
                        <div>
                            <h3 class="text-sm font-medium text-gray-700 mb-1">{{ $category }}</h3>
                            <div class="grid sm:grid-cols-2 gap-2">
                                @foreach ($items as $asset)
                                    <label class="flex items-center gap-2 border rounded-lg p-2 text-sm cursor-pointer has-[:checked]:border-indigo-500 has-[:checked]:bg-indigo-50">
                                        <input type="checkbox" name="asset_ids[]" value="{{ $asset->id }}" class="rounded"
                                               @checked(in_array($asset->id, array_map('intval', $picked)))
                                               @change="count += $event.target.checked ? 1 : -1"
                                               :disabled="!$el.checked && count >= max">
                                        <span class="flex-1">{{ $asset->code }} · {{ $asset->name }}</span>
                                        <x-asset-status :status="$asset->status()" />
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </fieldset>

                <p class="text-xs text-gray-500">Status shows today. A booked or borrowed asset may still be free on your dates: check its calendar on the Assets page.</p>
                <x-primary-button>Send request</x-primary-button>
            </form>
        </div>
    </div>
</x-app-layout>
