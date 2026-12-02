<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Check photos</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-4xl mx-auto px-4 space-y-4">
            <form method="GET" class="bg-white shadow rounded-xl p-4 flex flex-wrap items-end gap-3 text-sm">
                <label class="flex flex-col gap-1">
                    <span class="text-gray-500">Date</span>
                    <input type="date" name="date" value="{{ $date }}" max="{{ today()->toDateString() }}" class="rounded-lg border-gray-300 text-sm">
                </label>
                <button class="px-4 py-2 rounded-lg bg-gray-800 text-white">Show</button>
                <p class="text-gray-500 flex-1 min-w-[16rem]">Everyone who scanned that day. Failed face checks are listed first.
                    Open <strong>Check photo</strong> to see the registered photo next to each selfie.</p>
            </form>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-600">
                        <tr>
                            <th class="px-3 py-2">Employee</th>
                            <th class="px-3 py-2">In</th>
                            <th class="px-3 py-2">Out</th>
                            <th class="px-3 py-2">Face</th>
                            <th class="px-3 py-2"><span class="sr-only">Action</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($rows as $row)
                            <tr class="{{ $row['mismatch'] ? 'bg-red-50' : '' }}">
                                <td class="px-3 py-2">
                                    <div class="font-medium">{{ $row['day']->user->name }}</div>
                                    <div class="text-xs text-gray-500">{{ $row['day']->user->employee_id }}</div>
                                </td>
                                <td class="px-3 py-2">{{ $row['day']->checkIn?->server_time?->format('H:i') ?? '–' }}</td>
                                <td class="px-3 py-2">{{ $row['day']->checkOut?->server_time?->format('H:i') ?? '–' }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    @if ($row['mismatch'])
                                        <span class="px-2 py-0.5 rounded-full text-xs font-semibold bg-red-600 text-white">Did not match</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded-full text-xs bg-green-100 text-green-800">OK</span>
                                    @endif
                                    <span class="text-xs text-gray-500 ml-1">{{ $row['photos'] }} photo{{ $row['photos'] === 1 ? '' : 's' }}@if ($row['lowest'] !== null), lowest score {{ number_format((float) $row['lowest'], 2) }}@endif</span>
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <a href="{{ route('admin.days.photos', $row['day']) }}" class="px-3 py-1.5 rounded-md bg-indigo-600 text-white text-xs font-semibold whitespace-nowrap">Check photo</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-6 text-center text-gray-500">No scans with a photo on this day.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-gray-400">A score passes at {{ number_format($threshold, 2) }} or more.</p>
        </div>
    </div>
</x-app-layout>
