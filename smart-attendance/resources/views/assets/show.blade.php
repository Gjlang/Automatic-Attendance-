<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <a href="{{ route('assets.index') }}" class="text-sm text-indigo-600">&larr; Assets</a>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $asset->code }} · {{ $asset->name }}</h2>
            </div>
            @if ($asset->is_active)
                <a href="{{ route('borrow.create', ['asset' => [$asset->id]]) }}" class="px-3 py-2 bg-indigo-600 text-white rounded-lg text-sm">Borrow this</a>
            @endif
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <div class="bg-white shadow rounded-xl p-4 grid sm:grid-cols-4 gap-3 text-sm">
                <div><div class="text-gray-500">Status</div><x-asset-status :status="$asset->status()" /></div>
                <div><div class="text-gray-500">Category</div>{{ $asset->category->name }}</div>
                <div><div class="text-gray-500">Location / holder</div>{{ $asset->location ?? '—' }}</div>
                <div><div class="text-gray-500">Number</div>{{ $asset->asset_number ?? '—' }}</div>
                @if ($asset->notes)
                    <div class="sm:col-span-4"><div class="text-gray-500">Notes</div>{{ $asset->notes }}</div>
                @endif
                @unless ($asset->is_active)
                    <div class="sm:col-span-4 text-red-700">This asset is inactive and cannot be borrowed.</div>
                @endunless
            </div>

            <div class="grid md:grid-cols-2 gap-4">
                @foreach ($months as $month)
                    <div class="bg-white shadow rounded-xl p-4">
                        <h3 class="font-medium mb-2">{{ $month->format('F Y') }}</h3>
                        <div class="grid grid-cols-7 gap-1 text-center text-xs">
                            @foreach (['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'] as $dow)
                                <div class="text-gray-400">{{ $dow }}</div>
                            @endforeach
                            @for ($i = 1; $i < $month->dayOfWeekIso; $i++)
                                <div></div>
                            @endfor
                            @for ($d = $month->copy(); $d->month === $month->month; $d->addDay())
                                @php($state = $days[$d->toDateString()] ?? null)
                                <div @class([
                                    'py-1.5 rounded',
                                    'bg-amber-200 text-amber-900' => $state === 'approved',
                                    'bg-gray-200 text-gray-700' => $state === 'pending',
                                    'text-gray-300' => ! $state && $d->lt(today()),
                                    'ring-2 ring-indigo-500' => $d->isToday(),
                                ]) title="{{ $state ? ($state === 'approved' ? 'Booked' : 'Requested (pending)') : 'Free' }}">{{ $d->day }}</div>
                            @endfor
                        </div>
                    </div>
                @endforeach
            </div>
            <p class="text-xs text-gray-500 flex gap-4">
                <span><span class="inline-block w-3 h-3 rounded bg-amber-200 align-middle"></span> Booked</span>
                <span><span class="inline-block w-3 h-3 rounded bg-gray-200 align-middle"></span> Requested (pending)</span>
            </p>

            <div class="bg-white shadow rounded-xl">
                <h3 class="font-medium p-4 border-b">Booked dates</h3>
                <ul class="divide-y text-sm">
                    @forelse ($bookings as $loan)
                        <li class="p-4 flex flex-wrap items-center gap-3">
                            <span class="flex-1">{{ $loan->period() }}</span>
                            @if ($showBorrower)
                                <span class="text-gray-500">{{ $loan->user->name }}</span>
                            @endif
                            <x-asset-status :status="$loan->displayStatus()" />
                        </li>
                    @empty
                        <li class="p-4 text-gray-500">No bookings. This asset is free.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>
</x-app-layout>
