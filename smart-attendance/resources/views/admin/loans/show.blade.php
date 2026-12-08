<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="font-semibold text-xl text-gray-900 leading-tight">Borrow request #{{ $req->id }}</h1>
            <a href="{{ route('admin.assets-loans') }}#pending" class="btn-secondary btn-sm">All borrow requests</a>
        </div>
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />
            @include('admin.loans.partials.request-summary')

            @if ($req->status === 'pending')
                <div class="card card-pad flex flex-wrap items-start gap-4 text-sm">
                    <form method="POST" action="{{ route('admin.loan-requests.approve', $req) }}">
                        @csrf
                        <button class="btn-success">Approve</button>
                    </form>
                    <form method="POST" action="{{ route('admin.loan-requests.reject', $req) }}" class="flex-1 min-w-64 space-y-2"
                          onsubmit="return confirm('Do not approve this request?')">
                        @csrf
                        <label for="reason" class="block text-gray-800">Reason (optional, shown to the borrower)</label>
                        <textarea id="reason" name="reason" rows="2" maxlength="500" class="field">{{ old('reason') }}</textarea>
                        <button class="btn-danger">Do not approve</button>
                    </form>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
