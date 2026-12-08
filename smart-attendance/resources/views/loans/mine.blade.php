<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">My loans</h2>
            <a href="{{ route('borrow.create') }}" class="px-3 py-2 bg-indigo-600 text-white rounded-lg text-sm">Borrow</a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <div class="bg-white shadow rounded-xl">
                <h3 class="font-medium p-4 border-b">Active</h3>
                <ul class="divide-y">
                    @forelse ($active as $loan)
                        <li class="p-4 space-y-2" x-data="{ open: false }">
                            <div class="flex flex-wrap items-center gap-3 text-sm">
                                <span class="font-medium flex-1">{{ $loan->asset->code }} · {{ $loan->asset->name }}</span>
                                <span class="text-gray-500">{{ $loan->period() }}</span>
                                <x-asset-status :status="$loan->displayStatus()" />
                                @if ($loan->canReturn())
                                    <button type="button" @click="open = !open" class="px-3 py-1.5 bg-gray-800 text-white rounded-lg">Return</button>
                                @endif
                                @if ($loan->canCancel())
                                    <form method="POST" action="{{ route('loans.cancel', $loan) }}" onsubmit="return confirm('Cancel this booking?')">
                                        @csrf
                                        <button class="px-3 py-1.5 border border-red-300 text-red-700 rounded-lg">Cancel</button>
                                    </form>
                                @endif
                            </div>
                            @if ($loan->canReturn())
                                <form x-show="open" x-cloak method="POST" action="{{ route('loans.return', $loan) }}" class="flex flex-wrap items-end gap-2 text-sm">
                                    @csrf
                                    <div>
                                        <label for="returned_on_{{ $loan->id }}" class="block text-gray-600">Returned on</label>
                                        <input id="returned_on_{{ $loan->id }}" type="date" name="returned_on" value="{{ today()->toDateString() }}"
                                               min="{{ $loan->date_out->toDateString() }}" max="{{ today()->toDateString() }}" class="rounded-lg border-gray-300 text-sm">
                                    </div>
                                    <button class="px-3 py-2 bg-indigo-600 text-white rounded-lg">Confirm return</button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li class="p-4 text-sm text-gray-500">Nothing borrowed or booked. <a href="{{ route('assets.index') }}" class="text-indigo-600">Browse assets</a>.</li>
                    @endforelse
                </ul>
            </div>

            <div class="bg-white shadow rounded-xl">
                <h3 class="font-medium p-4 border-b">History</h3>
                <ul class="divide-y">
                    @forelse ($history as $loan)
                        <li class="p-4 flex flex-wrap items-center gap-3 text-sm">
                            <span class="flex-1">{{ $loan->asset->code }} · {{ $loan->asset->name }}</span>
                            <span class="text-gray-500">{{ $loan->period() }}</span>
                            @if ($loan->returned_on)
                                <span class="text-gray-500">Returned {{ $loan->returned_on->format('d M Y') }}@if ($loan->isLate()) ({{ $loan->daysLate() }} day(s) late)@endif</span>
                            @endif
                            <x-asset-status :status="$loan->displayStatus()" />
                            @if ($loan->status === 'rejected' && $loan->loanRequest?->rejection_reason)
                                <span class="basis-full text-gray-600">Reason: {{ $loan->loanRequest->rejection_reason }}</span>
                            @endif
                        </li>
                    @empty
                        <li class="p-4 text-sm text-gray-500">No history yet.</li>
                    @endforelse
                </ul>
            </div>
            {{ $history->links() }}
        </div>
    </div>
</x-app-layout>
