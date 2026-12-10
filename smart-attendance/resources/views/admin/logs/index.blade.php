<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">Logs</h2>
            <a href="{{ route('admin.exports.index') }}" class="text-sm text-indigo-600">My exports &rarr;</a>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <p class="text-sm text-gray-600">All logs are read-only. Exports never contain face templates or photos (only photo reference IDs); passwords, tokens and nonces are masked.</p>

            <div class="grid sm:grid-cols-2 gap-3">
                @foreach ($types as $key => $label)
                    <a href="{{ route('admin.logs.show', $key) }}" class="block bg-white shadow rounded-xl p-4 hover:bg-gray-50 font-medium">{{ $label }}</a>
                @endforeach
            </div>

            <form method="POST" action="{{ route('admin.logs.export') }}" class="bg-white shadow rounded-xl p-4 space-y-3 text-sm">
                @csrf
                <h3 class="font-semibold">Export all logs</h3>
                <p class="text-gray-600">One XLSX workbook with one sheet per log you may export. Built in the background; the download link works for {{ config('attendance.exports.ttl_hours') }} hours.</p>
                @foreach ($types as $key => $label)
                    <input type="hidden" name="types[]" value="{{ $key }}">
                @endforeach
                <input type="hidden" name="format" value="xlsx">
                <div class="flex flex-wrap gap-2 items-center">
                    <label>From <input type="date" name="from" class="rounded-lg border-gray-300 text-sm"></label>
                    <label>To <input type="date" name="to" class="rounded-lg border-gray-300 text-sm"></label>
                    <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Export all logs ({{ $types->count() }})</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
