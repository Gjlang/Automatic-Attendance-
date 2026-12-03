<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Loan history</h2>
            <div class="flex gap-2 text-sm">
                <a href="{{ route('admin.loans.export', $filters + ['format' => 'xlsx']) }}" class="px-3 py-2 bg-white border rounded-lg">Export Excel</a>
                <a href="{{ route('admin.loans.export', $filters + ['format' => 'csv']) }}" class="px-3 py-2 bg-white border rounded-lg">Export CSV</a>
            </div>
        </div>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            <form method="GET" class="bg-white shadow rounded-xl p-4 grid sm:grid-cols-6 gap-2">
                <select name="user_id" class="{{ $field }}" aria-label="Borrower">
                    <option value="">All borrowers</option>
                    @foreach ($users as $u)
                        <option value="{{ $u->id }}" @selected(($filters['user_id'] ?? null) == $u->id)>{{ $u->name }}</option>
                    @endforeach
                </select>
                <select name="asset_id" class="{{ $field }}" aria-label="Asset">
                    <option value="">All assets</option>
                    @foreach ($assets as $a)
                        <option value="{{ $a->id }}" @selected(($filters['asset_id'] ?? null) == $a->id)>{{ $a->code }} {{ $a->name }}</option>
                    @endforeach
                </select>
                <select name="status" class="{{ $field }}" aria-label="Status">
                    <option value="">All statuses</option>
                    @foreach (\App\Http\Controllers\Admin\LoanController::FILTER_STATUSES as $s)
                        <option value="{{ $s }}" @selected(($filters['status'] ?? null) === $s)>{{ ucfirst($s) }}</option>
                    @endforeach
                </select>
                <input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="{{ $field }}" aria-label="From">
                <input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="{{ $field }}" aria-label="To">
                <button class="px-4 py-2 bg-gray-800 text-white rounded-lg text-sm">Filter</button>
            </form>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-600">
                        <tr>
                            <th class="p-3">Asset</th><th class="p-3">Borrower</th><th class="p-3">Dates</th>
                            <th class="p-3">Returned</th><th class="p-3">Status</th><th class="p-3"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($loans as $loan)
                            <tr>
                                <td class="p-3">{{ $loan->asset->code }} · {{ $loan->asset->name }}</td>
                                <td class="p-3">{{ $loan->user->name }}</td>
                                <td class="p-3 whitespace-nowrap">{{ $loan->date_out->format('d M') }} – {{ $loan->expected_return->format('d M Y') }}</td>
                                <td class="p-3 whitespace-nowrap">
                                    {{ $loan->returned_on?->format('d M Y') ?? '—' }}
                                    @if ($loan->isLate() || $loan->isOverdue())
                                        <span class="text-red-700">({{ $loan->daysLate() }}d late)</span>
                                    @endif
                                </td>
                                <td class="p-3"><x-asset-status :status="$loan->displayStatus()" /></td>
                                <td class="p-3 whitespace-nowrap text-right">
                                    @if ($loan->canReturn())
                                        <form method="POST" action="{{ route('loans.return', $loan) }}" class="inline-flex gap-1">
                                            @csrf
                                            <input type="date" name="returned_on" value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}"
                                                   min="{{ $loan->date_out->toDateString() }}" class="{{ $field }} py-1" aria-label="Returned on">
                                            <button class="px-2 py-1 bg-gray-800 text-white rounded-lg">Mark returned</button>
                                        </form>
                                    @elseif ($loan->canCancel())
                                        <form method="POST" action="{{ route('loans.cancel', $loan) }}" class="inline" onsubmit="return confirm('Cancel this booking?')">
                                            @csrf
                                            <button class="px-2 py-1 border border-red-300 text-red-700 rounded-lg">Cancel</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-6 text-center text-gray-500">No loans match.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $loans->links() }}
        </div>
    </div>
</x-app-layout>
