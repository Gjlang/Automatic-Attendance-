<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Privacy</h2>
    </x-slot>

    @php($field = 'mt-1 block w-full rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-2xl mx-auto px-4 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm" role="status">{{ session('status') }}</div>
            @endif

            <section class="bg-white shadow rounded-2xl p-6">
                @include('privacy.face-notice')
            </section>

            <section class="bg-white shadow rounded-2xl p-6 text-sm space-y-2">
                <h3 class="font-semibold text-base">How long each kind of data is kept</h3>
                <table class="w-full">
                    <caption class="sr-only">Retention periods</caption>
                    <tbody class="divide-y">
                        @foreach ($retention as $what => $days)
                            <tr><th class="text-left font-normal py-1">{{ $what }}</th><td class="text-right">{{ $days }} days</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="text-gray-500 text-xs">Data needed for an open HR review or a legal matter is kept until that is closed.</p>
            </section>

            <section class="bg-white shadow rounded-2xl p-6 text-sm space-y-2">
                <h3 class="font-semibold text-base">Who can see it</h3>
                <ul class="list-disc ml-5 space-y-1">
                    <li><strong>You</strong>: your own attendance and verification results.</li>
                    <li><strong>HR</strong>: attendance of all employees, GPS distance and check results, to review and correct records. HR cannot see your face template.</li>
                    <li><strong>Management</strong>: summaries only (present, late, hours). No locations, scores or photos.</li>
                    <li><strong>Specially authorised staff</strong>: attendance selfies, only when needed. Every view is recorded.</li>
                    <li><strong>Nobody</strong> can read the face template itself. It is encrypted and only used by the matching system.</li>
                </ul>
            </section>

            <section class="bg-white shadow rounded-2xl p-6 text-sm space-y-3">
                <h3 class="font-semibold text-base">Your data</h3>
                <a href="{{ route('privacy.download') }}" class="inline-block px-4 py-2 rounded-lg bg-indigo-600 text-white">Download my data (Excel)</a>
                <p class="text-gray-500 text-xs">Attendance, verification results, leave, corrections and requests. Photos are given by HR on request.</p>
            </section>

            <form method="POST" action="{{ route('privacy.requests.store') }}" class="bg-white shadow rounded-2xl p-6 text-sm space-y-3">
                @csrf
                <h3 class="font-semibold text-base">Ask a question or make a request</h3>
                <div>
                    <label for="type" class="font-medium">Type</label>
                    <select id="type" name="type" class="{{ $field }}" required>
                        <option value="access">Access: a copy of everything held about me</option>
                        <option value="correction">Correction: something is wrong</option>
                        <option value="deletion">Deletion: delete data I think should not be kept</option>
                        <option value="objection">Objection: I do not agree with how my data is used</option>
                        <option value="concern">Concern or question</option>
                    </select>
                </div>
                <div>
                    <label for="details" class="font-medium">Details</label>
                    <textarea id="details" name="details" rows="3" class="{{ $field }}" required minlength="10">{{ old('details') }}</textarea>
                    <x-input-error :messages="$errors->get('details')" />
                </div>
                <button class="px-4 py-2 rounded-lg bg-gray-800 text-white">Send</button>
                <p class="text-gray-500 text-xs">You will get an answer within 21 days.</p>
            </form>

            @if ($requests->isNotEmpty())
                <section class="bg-white shadow rounded-2xl divide-y text-sm">
                    @foreach ($requests as $r)
                        <div class="p-4 space-y-1">
                            <div class="flex flex-wrap gap-2"><span class="font-medium">{{ ucfirst($r->type) }}</span>
                                <span class="text-gray-500">sent {{ $r->created_at->format('d M Y') }}, answer by {{ $r->due_date->format('d M Y') }}</span>
                                <span class="ml-auto">{{ str_replace('_', ' ', $r->status) }}</span></div>
                            @if ($r->response) <div class="text-gray-700">Reply: {{ $r->response }}</div> @endif
                        </div>
                    @endforeach
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
