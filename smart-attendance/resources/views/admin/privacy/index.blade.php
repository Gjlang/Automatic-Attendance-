<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Privacy officer</h2>
            <a href="{{ route('admin.access-matrix') }}" class="text-sm text-indigo-600">Who can see what &rarr;</a>
        </div>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <section class="bg-white shadow rounded-xl p-4 text-sm">
                <h3 class="font-semibold mb-2">Next retention purge (dry run, nothing changed)</h3>
                <div class="flex flex-wrap gap-2">
                    @foreach ($preview as $k => $n)
                        <div class="rounded-lg bg-gray-50 px-3 py-2"><div class="text-xs text-gray-500">{{ str_replace('_', ' ', $k) }}</div><div class="font-semibold">{{ $n }}</div></div>
                    @endforeach
                </div>
                <p class="text-xs text-gray-500 mt-2">Runs daily at 02:30 (<code>php artisan privacy:purge</code>). Retention periods are in Settings.</p>
            </section>

            <section class="space-y-2">
                <h3 class="font-semibold">Privacy requests</h3>
                @forelse ($requests as $r)
                    <article class="bg-white shadow rounded-xl p-4 text-sm space-y-2 {{ $r->isOverdue() ? 'border-l-4 border-red-500' : '' }}">
                        <div class="flex flex-wrap gap-3">
                            <span class="font-semibold">{{ $r->user->name }}</span><span>{{ ucfirst($r->type) }}</span>
                            <span class="text-gray-500">sent {{ $r->created_at->format('d M Y') }}</span>
                            <span class="{{ $r->isOverdue() ? 'text-red-700 font-semibold' : 'text-gray-500' }}">due {{ $r->due_date->format('d M Y') }}</span>
                            <span class="ml-auto">{{ str_replace('_', ' ', $r->status) }} @if ($r->handler) by {{ $r->handler->name }} @endif</span>
                        </div>
                        <div class="text-gray-700">"{{ $r->details }}"</div>
                        <form method="POST" action="{{ route('admin.privacy.requests.respond', $r) }}" class="flex flex-wrap gap-2">
                            @csrf
                            <select name="status" class="{{ $field }}" aria-label="Status">
                                @foreach (\App\Models\PrivacyRequest::STATUSES as $s)
                                    <option value="{{ $s }}" @selected($r->status === $s)>{{ str_replace('_', ' ', $s) }}</option>
                                @endforeach
                            </select>
                            <input name="response" value="{{ $r->response }}" required placeholder="Reply to the employee (required)" class="{{ $field }} flex-1" aria-label="Reply">
                            <button class="px-3 py-2 rounded-lg bg-gray-800 text-white">Save</button>
                        </form>
                    </article>
                @empty
                    <div class="bg-white shadow rounded-xl p-4 text-sm text-gray-500">No requests.</div>
                @endforelse
                {{ $requests->links() }}
            </section>

            <div class="grid md:grid-cols-2 gap-4">
                <form method="POST" action="{{ route('admin.privacy.legal-hold') }}" class="bg-white shadow rounded-xl p-4 text-sm space-y-2">
                    @csrf
                    <h3 class="font-semibold">Legal hold</h3>
                    <p class="text-gray-500 text-xs">Nothing of an employee on hold is purged (disputes, investigations).</p>
                    <select name="user_id" class="{{ $field }} w-full" required aria-label="Employee">
                        @foreach ($employees as $e) <option value="{{ $e->id }}">{{ $e->name }} ({{ $e->employee_id }})</option> @endforeach
                    </select>
                    <input name="reason" required placeholder="Reason (required)" class="{{ $field }} w-full" aria-label="Reason">
                    <div class="flex gap-2">
                        <button name="hold" value="1" class="px-3 py-2 rounded-lg bg-amber-600 text-white">Place hold</button>
                        <button name="hold" value="0" class="px-3 py-2 rounded-lg bg-gray-600 text-white">Lift hold</button>
                    </div>
                    @foreach ($held as $h) <div class="text-xs">On hold: {{ $h->name }} ({{ $h->legal_hold_reason }})</div> @endforeach
                </form>

                @can('view-face-data')
                    <form method="POST" action="{{ route('admin.privacy.biometrics.erase') }}" class="bg-white shadow rounded-xl p-4 text-sm space-y-2">
                        @csrf
                        <h3 class="font-semibold">Delete face data now</h3>
                        <p class="text-gray-500 text-xs">Deletes face template, registration photo and all selfies of the employee. Attendance records stay.</p>
                        <select name="user_id" class="{{ $field }} w-full" required aria-label="Employee">
                            @foreach ($employees as $e) <option value="{{ $e->id }}">{{ $e->name }} ({{ $e->employee_id }})</option> @endforeach
                        </select>
                        <input name="reason" required minlength="5" placeholder="Reason (required)" class="{{ $field }} w-full" aria-label="Reason">
                        <label class="flex items-center gap-2"><input type="checkbox" name="confirm" value="1" class="rounded"> I understand this cannot be undone</label>
                        <button class="px-3 py-2 rounded-lg bg-red-600 text-white">Delete face data</button>
                        <div class="pt-2 font-medium">Scheduled leaver deletions</div>
                        @forelse ($pendingDeletion as $u)
                            <div class="text-xs">{{ $u->name }}: {{ $u->biometric_delete_after->format('d M Y') }}{{ $u->legal_hold ? ' (on legal hold, waiting)' : '' }}</div>
                        @empty
                            <div class="text-xs text-gray-500">None.</div>
                        @endforelse
                    </form>
                @endcan
            </div>
        </div>
    </div>
</x-app-layout>
