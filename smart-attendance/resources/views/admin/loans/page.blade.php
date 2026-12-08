{{-- Assets & Loans: replaces Borrow requests, Loan history and Asset dashboard (their URLs redirect here). --}}
<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="font-semibold text-xl text-gray-900 leading-tight">Assets &amp; Loans</h1>
            <div class="flex flex-wrap gap-2 print:hidden">
                @can('manage-assets')
                    <a href="{{ route('admin.assets.index') }}" class="btn-secondary btn-sm">Manage assets</a>
                @endcan
                <button type="button" onclick="window.print()" class="btn-secondary btn-sm">Print</button>
            </div>
        </div>
    </x-slot>

    @php
        $sections = ['pending' => ['Pending requests', $pending->count()], 'active' => ['Active loans', $active->count()],
            'overdue' => ['Overdue', $overdue->count()], 'stock' => ['Stock', $stock->count()], 'history' => ['History', $loans->total()]];
        $today = today()->toDateString();
    @endphp

    <div class="py-4 sm:py-6" x-data="{ q: '' }">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-5">
            <x-flash />

            {{-- KPI cards --}}
            <section id="overview" aria-label="Overview" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                @foreach ($cards as $label => $value)
                    <div @class(['card card-pad',
                        'ring-red-300 bg-red-50' => $label === 'Overdue' && $value,
                        'ring-yellow-300 bg-yellow-50' => $label === 'Pending requests' && $value,
                        'ring-orange-300 bg-orange-50' => $label === 'Low stock' && $value])>
                        <div class="text-sm text-gray-600">{{ $label }}</div>
                        <div class="text-2xl sm:text-3xl font-semibold tabular-nums">{{ $value }}</div>
                    </div>
                @endforeach
            </section>

            {{-- Sticky section nav + shared search (filters the rows of every section on this page) --}}
            <div class="sticky top-0 z-20 -mx-4 px-4 sm:mx-0 sm:px-0 py-2 bg-gray-50/95 backdrop-blur print:hidden">
                <div class="flex flex-col lg:flex-row lg:items-center gap-2">
                    <nav aria-label="Sections" class="flex gap-2 overflow-x-auto">
                        @foreach ($sections as $id => [$label, $count])
                            <a href="#{{ $id }}" class="btn-secondary btn-sm whitespace-nowrap">
                                {{ $label }} <span class="badge bg-gray-100 text-gray-800 ring-gray-300">{{ $count }}</span>
                            </a>
                        @endforeach
                    </nav>
                    <label class="lg:ms-auto lg:w-72">
                        <span class="sr-only">Search this page</span>
                        <input type="search" x-model.debounce.150ms="q" placeholder="Search borrower, asset, item…" class="field">
                    </label>
                </div>
            </div>

            {{-- Pending requests --}}
            <section id="pending" class="card scroll-mt-24" aria-labelledby="pending-h">
                <h2 id="pending-h" class="section-title card-pad border-b border-gray-100">Pending requests ({{ $pending->count() }})</h2>
                <div class="divide-y divide-gray-100">
                    @forelse ($pending as $req)
                        @php($first = $req->loans->first())
                        <div class="card-pad space-y-3" x-show="! q || $el.dataset.search.includes(q.toLowerCase())"
                             data-search="{{ Str::lower($req->user->name.' '.$req->loans->map(fn ($l) => $l->asset->code.' '.$l->asset->name)->join(' ')) }}">
                            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <div>
                                    <a href="{{ route('admin.loan-requests.show', $req) }}" class="font-semibold text-brand-700 hover:underline">#{{ $req->id }} · {{ $req->user->name }}</a>
                                    <span class="text-gray-600">asked {{ $req->created_at->diffForHumans() }}</span>
                                </div>
                                @if ($first)
                                    <span class="text-gray-800">{{ $first->date_out->format('D d M Y') }} to {{ $first->expected_return->format('D d M Y') }}</span>
                                @endif
                            </div>
                            <ul class="text-sm flex flex-wrap gap-2">
                                @foreach ($req->loans as $loan)
                                    <li @class(['px-2 py-1 rounded-lg bg-gray-50 ring-1 ring-gray-200', 'line-through text-gray-500' => $loan->status !== 'pending'])>
                                        <a href="{{ route('assets.show', $loan->asset) }}" class="text-brand-700 font-medium">{{ $loan->asset->code }}</a> {{ $loan->asset->name }}
                                        @if ($loan->status !== 'pending') ({{ $loan->status }}) @endif
                                    </li>
                                @endforeach
                            </ul>
                            <div class="flex flex-wrap items-start gap-2" x-data="{ rejecting: false }">
                                <form method="POST" action="{{ route('admin.loan-requests.approve', $req) }}">
                                    @csrf
                                    <button class="btn-success">Approve</button>
                                </form>
                                <button type="button" class="btn-ghost-danger" x-show="! rejecting" @click="rejecting = true; $nextTick(() => $refs.reason.focus())">Reject…</button>
                                <form method="POST" action="{{ route('admin.loan-requests.reject', $req) }}" x-show="rejecting" x-cloak class="flex flex-1 flex-wrap items-center gap-2 min-w-[16rem]">
                                    @csrf
                                    <label class="flex-1 min-w-[12rem]">
                                        <span class="sr-only">Reason for rejecting request #{{ $req->id }} (shown to the borrower)</span>
                                        <input type="text" name="reason" x-ref="reason" maxlength="500" required placeholder="Reason (shown to the borrower)" class="field">
                                    </label>
                                    <button class="btn-danger">Reject</button>
                                    <button type="button" class="btn-secondary" @click="rejecting = false">Cancel</button>
                                </form>
                                <a href="{{ route('admin.loan-requests.show', $req) }}" class="btn-secondary">Details and stock</a>
                            </div>
                        </div>
                    @empty
                        <p class="empty-state">No pending requests. New ones show up here and in your email.</p>
                    @endforelse
                </div>
            </section>

            {{-- Active loans (on loan + booked ahead), overdue highlighted --}}
            <section id="active" class="card scroll-mt-24 overflow-hidden" aria-labelledby="active-h">
                <h2 id="active-h" class="section-title card-pad border-b border-gray-100">Active loans ({{ $active->count() }})</h2>
                @include('admin.loans.partials.loan-table', ['rows' => $active, 'empty' => 'Nothing on loan or booked right now.'])
            </section>

            {{-- Overdue --}}
            <section id="overdue" class="card scroll-mt-24 overflow-hidden" aria-labelledby="overdue-h">
                <h2 id="overdue-h" class="section-title card-pad border-b border-gray-100 text-red-800">Overdue ({{ $overdue->count() }})</h2>
                @include('admin.loans.partials.loan-table', ['rows' => $overdue, 'empty' => 'Nothing overdue.'])
            </section>

            {{-- Stock: every category, today --}}
            <section id="stock" class="card scroll-mt-24 overflow-hidden" aria-labelledby="stock-h">
                <div class="card-pad border-b border-gray-100">
                    <h2 id="stock-h" class="section-title">Stock today ({{ $stock->count() }} items)</h2>
                    <p class="muted">Lowest availability first. Pending = held by open requests. On loan includes overdue items.</p>
                </div>
                @if ($stock->isEmpty())
                    <p class="empty-state">No active assets yet.</p>
                @else
                    <table class="table-stack">
                        <thead><tr><th>Item</th><th class="sm:text-right">Price</th><th class="sm:text-right">Total</th><th class="sm:text-right">Available</th><th class="sm:text-right">On loan</th><th class="sm:text-right">Pending</th><th><span class="sr-only">Flag</span></th></tr></thead>
                        <tbody>
                            @foreach ($stock as $s)
                                <tr @class(['bg-orange-50/60' => $s['low']]) x-show="! q || $el.dataset.search.includes(q.toLowerCase())" data-search="{{ Str::lower($s['item']) }}">
                                    <td data-label="Item" class="font-medium">{{ $s['item'] }}</td>
                                    <td data-label="Price" class="sm:text-right tabular-nums whitespace-nowrap">{{ $s['price'] ?? '—' }}</td>
                                    <td data-label="Total" class="sm:text-right tabular-nums">{{ $s['total'] }}</td>
                                    <td data-label="Available" class="sm:text-right tabular-nums font-semibold">{{ $s['available'] }}</td>
                                    <td data-label="On loan" class="sm:text-right tabular-nums">{{ $s['on_loan'] }}</td>
                                    <td data-label="Pending" class="sm:text-right tabular-nums">{{ $s['pending'] }}</td>
                                    <td>@if ($s['low'])<x-asset-status status="low" />@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </section>

            {{-- History: every loan, server filters + paging + export (as the old Loan history page) --}}
            <section id="history" class="card scroll-mt-24 overflow-hidden" aria-labelledby="history-h">
                <div class="card-pad border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                    <h2 id="history-h" class="section-title">History ({{ $loans->total() }})</h2>
                    <div class="flex gap-2 print:hidden">
                        <a href="{{ route('admin.loans.export', $filters + ['format' => 'xlsx']) }}" class="btn-secondary btn-sm">Export Excel</a>
                        <a href="{{ route('admin.loans.export', $filters + ['format' => 'csv']) }}" class="btn-secondary btn-sm">Export CSV</a>
                    </div>
                </div>
                <form method="GET" action="{{ route('admin.assets-loans') }}#history" class="card-pad grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-6 gap-2 border-b border-gray-100 print:hidden">
                    <select name="user_id" class="field" aria-label="Borrower">
                        <option value="">All borrowers</option>
                        @foreach ($users as $u)
                            <option value="{{ $u->id }}" @selected(($filters['user_id'] ?? null) == $u->id)>{{ $u->name }}</option>
                        @endforeach
                    </select>
                    <select name="asset_id" class="field" aria-label="Asset">
                        <option value="">All assets</option>
                        @foreach ($assets as $a)
                            <option value="{{ $a->id }}" @selected(($filters['asset_id'] ?? null) == $a->id)>{{ $a->code }} {{ $a->name }}</option>
                        @endforeach
                    </select>
                    <select name="status" class="field" aria-label="Status">
                        <option value="">All statuses</option>
                        @foreach (\App\Http\Controllers\Admin\LoanController::FILTER_STATUSES as $s)
                            <option value="{{ $s }}" @selected(($filters['status'] ?? null) === $s)>{{ ucfirst($s) }}</option>
                        @endforeach
                    </select>
                    <input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="field" aria-label="From">
                    <input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="field" aria-label="To">
                    <div class="flex gap-2">
                        <button class="btn-primary flex-1">Filter</button>
                        @if (array_filter($filters))
                            <a href="{{ route('admin.assets-loans') }}#history" class="btn-secondary">Clear</a>
                        @endif
                    </div>
                </form>
                @include('admin.loans.partials.loan-table', ['rows' => $loans, 'empty' => 'No loans match these filters.'])
                <div class="card-pad print:hidden">{{ $loans->links() }}</div>
            </section>
        </div>
    </div>
</x-app-layout>
