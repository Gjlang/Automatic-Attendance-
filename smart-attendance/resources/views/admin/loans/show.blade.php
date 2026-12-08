<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Borrow request #{{ $req->id }}</h2>
            <a href="{{ route('admin.loan-requests.index') }}" class="text-sm text-indigo-600">All borrow requests</a>
        </div>
    </x-slot>

    @php($first = $req->loans->first())
    <div class="py-6">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <div class="bg-white shadow rounded-xl p-4 space-y-3 text-sm">
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <div><dt class="text-gray-500">Borrower</dt><dd class="font-medium">{{ $req->user->name }}</dd></div>
                    <div><dt class="text-gray-500">Department</dt><dd>{{ $req->user->department?->name ?? '—' }}</dd></div>
                    @if ($first)
                        <div><dt class="text-gray-500">Date out</dt><dd>{{ $first->date_out->format('D d M Y') }}</dd></div>
                        <div><dt class="text-gray-500">Expected return</dt><dd>{{ $first->expected_return->format('D d M Y') }}</dd></div>
                    @endif
                    <div><dt class="text-gray-500">Status</dt><dd class="font-medium">{{ ucfirst($req->status) }}</dd></div>
                    <div><dt class="text-gray-500">Asked</dt><dd>{{ $req->created_at->format('d M Y H:i') }}</dd></div>
                </dl>

                <table class="w-full text-left">
                    <thead class="text-gray-500"><tr><th class="py-1">Code</th><th>Name</th><th>Category</th><th>Item status</th></tr></thead>
                    <tbody>
                        @foreach ($req->loans as $loan)
                            <tr class="border-t">
                                <td class="py-1"><a href="{{ route('assets.show', $loan->asset) }}" class="text-indigo-600">{{ $loan->asset->code }}</a></td>
                                <td>{{ $loan->asset->name }}</td>
                                <td>{{ $loan->asset->category?->name }}</td>
                                <td>{{ $loan->displayStatus() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($req->status === 'pending')
                <div class="bg-white shadow rounded-xl p-4 space-y-2 text-sm">
                    <h3 class="font-semibold">Stock for these dates (live)</h3>
                    @if ($stock)
                        <table class="w-full text-left">
                            <thead class="text-gray-500"><tr><th class="py-1">Category</th><th class="text-right">Total</th><th class="text-right">Free</th><th class="text-right">Requested</th><th class="text-right">Free after approval</th></tr></thead>
                            <tbody>
                                @foreach ($stock as $s)
                                    <tr class="border-t">
                                        <td class="py-1">{{ $s['category'] }}</td>
                                        <td class="text-right">{{ $s['total'] }}</td>
                                        <td class="text-right">{{ $s['free'] }}</td>
                                        <td class="text-right">{{ $s['requested'] }}</td>
                                        <td @class(['text-right', 'text-red-600 font-semibold' => $s['free_after'] < 0])>{{ $s['free_after'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="text-gray-500">No open items in this request.</p>
                    @endif
                    @if ($stockProblem)
                        <p class="p-2 rounded bg-red-50 text-red-700" role="alert">
                            Warning: not enough free stock for these dates, or an item is no longer available
                            @php($unavailable = collect($stock)->pluck('unavailable')->flatten())
                            @if ($unavailable->isNotEmpty()) ({{ $unavailable->join(', ') }})@endif.
                            Approving may fail.
                        </p>
                    @endif
                </div>

                <div class="bg-white shadow rounded-xl p-4 flex flex-wrap items-start gap-4 text-sm">
                    <form method="POST" action="{{ route('admin.loan-requests.approve', $req) }}">
                        @csrf
                        <button class="px-4 py-2 bg-green-600 text-white rounded-lg">Approve</button>
                    </form>
                    <form method="POST" action="{{ route('admin.loan-requests.reject', $req) }}" class="flex-1 min-w-64 space-y-2"
                          onsubmit="return confirm('Do not approve this request?')">
                        @csrf
                        <label for="reason" class="block text-gray-700">Reason (optional, shown to the borrower)</label>
                        <textarea id="reason" name="reason" rows="2" maxlength="500" class="w-full rounded-lg border-gray-300">{{ old('reason') }}</textarea>
                        <button class="px-4 py-2 bg-red-600 text-white rounded-lg">Do not approve</button>
                    </form>
                </div>
            @else
                <div class="bg-white shadow rounded-xl p-4 text-sm space-y-1">
                    @if ($req->status === 'cancelled')
                        <p>Cancelled by the borrower.</p>
                    @endif
                    @if ($req->decided_at)
                        <p>Decided by <span class="font-medium">{{ $req->decider?->name ?? 'unknown' }}</span>
                            on {{ $req->decided_at->format('d M Y H:i') }}.</p>
                    @endif
                    @if ($req->rejection_reason)
                        <p><span class="text-gray-500">Reason:</span> {{ $req->rejection_reason }}</p>
                    @endif
                    <p class="text-gray-500">No action needed.</p>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
