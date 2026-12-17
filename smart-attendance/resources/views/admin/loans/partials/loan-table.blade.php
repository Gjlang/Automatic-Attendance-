{{-- Loans table used by every section of Assets & Loans. Return / cancel use the same routes and LoanPolicy as before. --}}
@if ($rows->isEmpty())
    <p class="empty-state">{{ $empty }}</p>
@else
    @php($today = today()->toDateString())
    <table class="table-stack">
        <thead><tr><th>Asset</th><th>Borrower</th><th>Dates</th><th>Returned</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
            @foreach ($rows as $loan)
                <tr @class(['bg-red-50' => $loan->isOverdue()]) x-show="! q || $el.dataset.search.includes(q.toLowerCase())"
                    data-search="{{ Str::lower($loan->asset->code.' '.$loan->asset->name.' '.$loan->user->name) }}">
                    {{-- One wrapper per cell: on phones the cell is a flex row (label | value). --}}
                    <td data-label="Asset"><span><span class="font-medium">{{ $loan->asset->code }}</span> · {{ $loan->asset->name }}</span></td>
                    <td data-label="Borrower">{{ $loan->user->label() }}</td>
                    <td data-label="Dates" class="whitespace-nowrap">{{ $loan->date_out->format('d M') }} – {{ $loan->expected_return->uiDate() }}</td>
                    <td data-label="Returned" class="whitespace-nowrap"><span>
                        {{ $loan->returned_on?->uiDate() ?? '—' }}
                        @if ($loan->isLate() || $loan->isOverdue())
                            <span class="text-red-800 font-medium">({{ $loan->daysLate() }}d late)</span>
                        @endif
                    </span></td>
                    <td data-label="Status"><x-asset-status :status="$loan->displayStatus()" /></td>
                    <td class="sm:text-right print:hidden">
                        @if ($loan->canReturn() && (int) $loan->user_id === (int) auth()->id())
                            <span class="text-xs text-gray-500">Your own loan: another approver confirms the return.</span>
                        @elseif ($loan->canReturn())
                            <form method="POST" action="{{ route('loans.return', $loan) }}" class="inline-flex flex-wrap justify-end gap-2">
                                @csrf
                                <input type="date" name="returned_on" value="{{ $loan->returned_on?->toDateString() ?? $today }}" max="{{ $today }}"
                                       min="{{ $loan->date_out->toDateString() }}" class="field w-auto" aria-label="Returned on, {{ $loan->asset->code }}">
                                <button class="btn-primary">{{ $loan->returnRequested() ? 'Confirm return' : 'Mark returned' }}</button>
                            </form>
                            @if ($loan->returnRequested())
                                <form method="POST" action="{{ route('admin.loans.return-decline', $loan) }}" class="inline" data-confirm="The item stays on loan and the borrower is told. Continue?">
                                    @csrf
                                    <button class="btn-ghost-danger">Not back</button>
                                </form>
                            @endif
                        @elseif ($loan->canCancel())
                            <form method="POST" action="{{ route('loans.cancel', $loan) }}" class="inline" data-confirm="Cancel this booking?">
                                @csrf
                                <button class="btn-ghost-danger">Cancel</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
