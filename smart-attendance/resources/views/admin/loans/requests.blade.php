<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Borrow requests</h2>
            <div class="flex gap-3 text-sm">
                <a href="{{ route('admin.asset-dashboard') }}" class="text-indigo-600">Asset dashboard</a>
                <a href="{{ route('admin.loans.index') }}" class="text-indigo-600">Loan history</a>
            </div>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            @forelse ($requests as $req)
                @php($first = $req->loans->first())
                <div class="bg-white shadow rounded-xl p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <div>
                            <a href="{{ route('admin.loan-requests.show', $req) }}" class="font-medium text-indigo-600">#{{ $req->id }} · {{ $req->user->name }}</a>
                            <span class="text-gray-500">asked {{ $req->created_at->diffForHumans() }}</span>
                        </div>
                        @if ($first)
                            <span class="text-gray-700">{{ $first->date_out->format('D d M Y') }} to {{ $first->expected_return->format('D d M Y') }}</span>
                        @endif
                    </div>
                    <ul class="text-sm list-disc ps-5">
                        @foreach ($req->loans as $loan)
                            <li @class(['line-through text-gray-400' => $loan->status !== 'pending'])>
                                <a href="{{ route('assets.show', $loan->asset) }}" class="text-indigo-600">{{ $loan->asset->code }}</a> {{ $loan->asset->name }}
                                @if ($loan->status !== 'pending') ({{ $loan->status }}) @endif
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex flex-wrap items-center gap-2">
                        <form method="POST" action="{{ route('admin.loan-requests.approve', $req) }}">
                            @csrf
                            <button class="px-4 py-2 bg-green-600 text-white rounded-lg text-sm">Approve</button>
                        </form>
                        <form method="POST" action="{{ route('admin.loan-requests.reject', $req) }}" onsubmit="return confirm('Reject this request?')" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <input type="text" name="reason" maxlength="500" placeholder="Reason (optional)" aria-label="Reason for request #{{ $req->id }} (optional)"
                                   class="rounded-lg border-gray-300 text-sm">
                            <button class="px-4 py-2 bg-red-600 text-white rounded-lg text-sm">Reject</button>
                        </form>
                        <a href="{{ route('admin.loan-requests.show', $req) }}" class="text-sm text-indigo-600">Details and stock</a>
                    </div>
                </div>
            @empty
                <div class="bg-white shadow rounded-xl p-6 text-center text-sm text-gray-500">No pending requests.</div>
            @endforelse
        </div>
    </div>
</x-app-layout>
