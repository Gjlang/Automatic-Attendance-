<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Asset dashboard</h2>
            <div class="flex flex-wrap gap-3 text-sm">
                <a href="{{ route('admin.loan-requests.index') }}" class="text-indigo-600">Requests ({{ $pendingRequests }})</a>
                <a href="{{ route('admin.loans.index') }}" class="text-indigo-600">Loan history</a>
                @can('manage-assets')
                    <a href="{{ route('admin.assets.index') }}" class="text-indigo-600">Manage assets</a>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                @foreach ($cards as $label => $value)
                    <div @class([
                        'rounded-xl shadow p-4',
                        'bg-white' => $label === 'Total',
                        'bg-green-50' => $label === 'Available',
                        'bg-amber-50' => $label === 'Borrowed',
                        'bg-red-50' => $label === 'Overdue',
                    ])>
                        <div class="text-sm text-gray-600">{{ $label }}</div>
                        <div class="text-3xl font-semibold">{{ $value }}</div>
                    </div>
                @endforeach
            </div>

            <div class="grid lg:grid-cols-2 gap-4">
                <div class="bg-white shadow rounded-xl">
                    <h3 class="font-medium p-4 border-b text-red-700">Overdue</h3>
                    <ul class="divide-y text-sm">
                        @forelse ($overdue as $loan)
                            <li class="p-4 flex flex-wrap gap-2 justify-between">
                                <span>{{ $loan->asset->code }} · {{ $loan->asset->name }} — {{ $loan->user->name }}</span>
                                <span class="text-red-700">due {{ $loan->expected_return->format('d M') }}, {{ $loan->daysLate() }}d late</span>
                            </li>
                        @empty
                            <li class="p-4 text-gray-500">Nothing overdue.</li>
                        @endforelse
                    </ul>
                </div>
                <div class="bg-white shadow rounded-xl">
                    <h3 class="font-medium p-4 border-b">Recent loans</h3>
                    <ul class="divide-y text-sm">
                        @forelse ($recent as $loan)
                            <li class="p-4 flex flex-wrap items-center gap-2 justify-between">
                                <span>{{ $loan->asset->code }} — {{ $loan->user->name }} · {{ $loan->date_out->format('d M') }}–{{ $loan->expected_return->format('d M') }}</span>
                                <x-asset-status :status="$loan->displayStatus()" />
                            </li>
                        @empty
                            <li class="p-4 text-gray-500">No loans yet.</li>
                        @endforelse
                    </ul>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
