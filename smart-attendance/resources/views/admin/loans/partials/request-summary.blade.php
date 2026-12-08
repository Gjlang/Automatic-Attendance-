{{-- Request details + live stock for its categories. Used by the review page and the no-login email decision page. --}}
@php($first = $req->loans->first())
<div class="card card-pad space-y-4 text-sm">
    <dl class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div><dt class="text-gray-600">Borrower</dt><dd class="font-semibold">{{ $req->user->name }}</dd></div>
        <div><dt class="text-gray-600">Department</dt><dd>{{ $req->user->department?->name ?? '—' }}</dd></div>
        @if ($first)
            <div><dt class="text-gray-600">Date out</dt><dd>{{ $first->date_out->format('D d M Y') }}</dd></div>
            <div><dt class="text-gray-600">Expected return</dt><dd>{{ $first->expected_return->format('D d M Y') }}</dd></div>
        @endif
        <div><dt class="text-gray-600">Quantity</dt><dd>{{ $req->loans->count() }} item(s)</dd></div>
        <div><dt class="text-gray-600">Status</dt><dd><x-asset-status :status="$req->status" /></dd></div>
        <div><dt class="text-gray-600">Asked</dt><dd>{{ $req->created_at->format('d M Y H:i') }}</dd></div>
    </dl>

    <table class="table-stack">
        <thead><tr><th>Code</th><th>Name</th><th>Category</th><th class="sm:text-right">Price</th><th>Item status</th></tr></thead>
        <tbody>
            @foreach ($req->loans as $loan)
                <tr>
                    <td data-label="Code" class="font-medium">{{ $loan->asset->code }}</td>
                    <td data-label="Name">{{ $loan->asset->name }}</td>
                    <td data-label="Category">{{ $loan->asset->category?->name }}</td>
                    <td data-label="Price" class="sm:text-right tabular-nums">{{ \App\Models\Asset::money($loan->asset->price) ?? '—' }}</td>
                    <td data-label="Item status"><x-asset-status :status="$loan->displayStatus()" /></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@if ($req->status === 'pending')
    <div class="card card-pad space-y-2 text-sm">
        <h2 class="section-title">Stock for these dates (live)</h2>
        @if ($stock)
            <table class="table-stack">
                <thead><tr><th>Category</th><th class="sm:text-right">Total</th><th class="sm:text-right">Free</th><th class="sm:text-right">Requested</th><th class="sm:text-right">Free after approval</th></tr></thead>
                <tbody>
                    @foreach ($stock as $s)
                        <tr>
                            <td data-label="Category">{{ $s['category'] }}</td>
                            <td data-label="Total" class="sm:text-right">{{ $s['total'] }}</td>
                            <td data-label="Free" class="sm:text-right">{{ $s['free'] }}</td>
                            <td data-label="Requested" class="sm:text-right">{{ $s['requested'] }}</td>
                            <td data-label="Free after approval" @class(['sm:text-right', 'text-red-700 font-semibold' => $s['free_after'] < 0])>{{ $s['free_after'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="text-gray-600">No open items in this request.</p>
        @endif
        @if (\App\Services\LoanService::stockHasProblem($stock))
            <p class="p-3 rounded-xl bg-red-50 text-red-800 ring-1 ring-red-600/30" role="alert">
                Warning: not enough free stock for these dates, or an item is no longer available
                @php($unavailable = collect($stock)->pluck('unavailable')->flatten())
                @if ($unavailable->isNotEmpty()) ({{ $unavailable->join(', ') }})@endif.
                Approving may fail.
            </p>
        @endif
    </div>
@else
    <div class="card card-pad text-sm space-y-1">
        @if ($req->status === 'cancelled')
            <p>Cancelled by the borrower.</p>
        @endif
        @if ($req->decided_at)
            <p>Decided by <span class="font-medium">{{ $req->decider?->name ?? 'email link' }}</span>
                on {{ $req->decided_at->format('d M Y H:i') }}.</p>
        @endif
        @if ($req->rejection_reason)
            <p><span class="text-gray-600">Reason:</span> {{ $req->rejection_reason }}</p>
        @endif
        <p class="text-gray-600">No action needed.</p>
    </div>
@endif
