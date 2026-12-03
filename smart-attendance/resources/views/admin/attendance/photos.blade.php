<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Check photo: {{ $day->user->name }}</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-4xl mx-auto px-4 space-y-4">
            <div class="bg-white shadow rounded-xl p-4 text-sm flex flex-wrap gap-x-6 gap-y-1">
                <div><span class="text-gray-500">Employee</span> <strong>{{ $day->user->name }}</strong> ({{ $day->user->employee_id }})</div>
                <div><span class="text-gray-500">Date</span> <strong>{{ $day->work_date->format('D d M Y') }}</strong></div>
                <div><span class="text-gray-500">Status</span> <strong>{{ str_replace('_', ' ', $day->day_status ?? '-') }}</strong></div>
                <a href="{{ route('admin.attendance.index', ['from' => $day->work_date->toDateString()]) }}" class="ml-auto text-indigo-600">&larr; Back to dashboard</a>
            </div>

            <p class="text-sm text-gray-600">
                Left: the face photo HR registered. Right: the selfie taken at the scan. Check they are the same person.
                Match score: higher is more alike, it passes at {{ number_format($threshold, 2) }} or more.
            </p>

            @forelse ($rows as $row)
                @php
                    $check = $row['check'];
                    [$label, $cls] = match ($check->match_result) {
                        'face_verified' => ['Matched', 'bg-green-100 text-green-800'],
                        'rejected_face_mismatch' => ['Did not match', 'bg-red-600 text-white'],
                        default => [str_replace('_', ' ', (string) $check->match_result), 'bg-amber-100 text-amber-800'],
                    };
                @endphp
                <div class="bg-white shadow rounded-xl p-4 space-y-3" data-check="{{ $check->id }}">
                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <strong>{{ $check->attempt?->type === 'out' ? 'Check-out' : 'Check-in' }}</strong>
                        <span class="text-gray-500">{{ $check->attempt?->server_time?->format('H:i:s') }}</span>
                        <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $cls }}">{{ $label }}</span>
                        @if ($check->match_score !== null)
                            <span class="text-gray-600">score {{ number_format((float) $check->match_score, 2) }}</span>
                        @endif
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <figure class="space-y-1">
                            <figcaption class="text-xs font-medium text-gray-500">Registered photo{{ $row['replaced'] ? ' (since replaced)' : '' }}</figcaption>
                            @if ($row['registered'])
                                <img src="{{ $row['registered'] }}" alt="Registered face photo of {{ $day->user->name }}" class="w-full max-w-xs aspect-[3/4] object-cover rounded-lg bg-gray-100">
                            @else
                                <div class="w-full max-w-xs aspect-[3/4] rounded-lg bg-gray-100 flex items-center justify-center text-xs text-gray-500">No registered photo</div>
                            @endif
                        </figure>
                        <figure class="space-y-1">
                            <figcaption class="text-xs font-medium text-gray-500">Selfie at the scan</figcaption>
                            @if ($row['selfie'])
                                <img src="{{ $row['selfie'] }}" alt="Scan selfie, {{ $check->attempt?->server_time?->format('H:i') }}" class="w-full max-w-xs aspect-[3/4] object-cover rounded-lg bg-gray-100">
                            @else
                                <div class="w-full max-w-xs aspect-[3/4] rounded-lg bg-gray-100 flex items-center justify-center text-xs text-gray-500">No selfie (deleted or camera unavailable)</div>
                            @endif
                        </figure>
                    </div>
                </div>
            @empty
                <div class="bg-white shadow rounded-xl p-6 text-center text-sm text-gray-500">No face photos for this day.</div>
            @endforelse

            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm" role="status">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm" role="alert">{{ $errors->first() }}</div>
            @endif

            @can('review-attendance')
                @if ($pending->isNotEmpty())
                    <section class="bg-amber-50 border border-amber-200 rounded-xl p-4 space-y-3" aria-labelledby="decide-heading">
                        <h3 id="decide-heading" class="font-semibold text-sm">Is this really {{ $day->user->name }}? Approve or reject</h3>
                        @foreach ($pending as $record)
                            <form method="POST" class="flex flex-wrap items-center gap-2 text-sm">
                                @csrf
                                <span class="font-medium w-28">{{ $record->type === 'out' ? 'Check-out' : 'Check-in' }} {{ $record->server_time->format('H:i') }}</span>
                                <label class="sr-only" for="comment-{{ $record->id }}">Comment</label>
                                <input id="comment-{{ $record->id }}" name="comment" required minlength="3" placeholder="Comment (required)"
                                       class="rounded-lg border-gray-300 text-sm flex-1 min-w-[10rem]">
                                <button formaction="{{ route('admin.review.decide', [$record, 'approve']) }}" class="px-3 py-2 bg-green-600 text-white rounded-lg">Approve, they were in</button>
                                <button formaction="{{ route('admin.review.decide', [$record, 'reject']) }}" class="px-3 py-2 bg-red-600 text-white rounded-lg">Reject</button>
                            </form>
                        @endforeach
                    </section>
                @endif
            @endcan

            <div class="flex flex-wrap gap-4 text-sm">
                @can('review-attendance')
                    <a href="{{ route('admin.review.index') }}" class="text-indigo-600">Go to Review (approve / reject)</a>
                @endcan
                @can('correct-attendance')
                    <a href="{{ route('admin.days.show', $day) }}" class="text-indigo-600">Correct this day</a>
                @endcan
            </div>
            <p class="text-xs text-gray-400">Photo links expire after a few minutes. Every view is recorded in the access log.</p>
        </div>
    </div>
</x-app-layout>
