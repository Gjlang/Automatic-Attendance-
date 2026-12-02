<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $def['label'] }}</h2>
            <a href="{{ route('admin.logs.index') }}" class="text-sm text-indigo-600">&larr; All logs</a>
        </div>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <form method="GET" class="bg-white shadow rounded-xl p-4 grid grid-cols-2 md:grid-cols-6 gap-2 text-sm">
                <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search" class="{{ $field }} col-span-2" aria-label="Search">
                <input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="{{ $field }}" aria-label="From">
                <input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="{{ $field }}" aria-label="To">
                <select name="department_id" class="{{ $field }}" aria-label="Department">
                    <option value="">All departments</option>
                    @foreach ($departments as $d) <option value="{{ $d->id }}" @selected(($filters['department_id'] ?? null) == $d->id)>{{ $d->name }}</option> @endforeach
                </select>
                @if ($def['status'])
                    <input name="status" value="{{ $filters['status'] ?? '' }}" placeholder="{{ str_replace('_', ' ', $def['status']) }}" class="{{ $field }}" aria-label="Status">
                @endif
                <button class="px-3 py-2 bg-gray-800 text-white rounded-lg">Filter</button>
            </form>

            <form method="POST" action="{{ route('admin.logs.export') }}" class="flex flex-wrap gap-2 items-center text-sm">
                @csrf
                <input type="hidden" name="types[]" value="{{ $type }}">
                @foreach ($filters as $k => $v) @if ($v !== null && $v !== '') <input type="hidden" name="{{ $k }}" value="{{ $v }}"> @endif @endforeach
                <span class="text-gray-600">Export {{ $rows->total() }} rows with these filters:</span>
                <button name="format" value="xlsx" class="px-3 py-1.5 rounded-lg bg-green-700 text-white">XLSX</button>
                <button name="format" value="csv" class="px-3 py-1.5 rounded-lg bg-gray-600 text-white">CSV</button>
                @if ($rows->total() <= config('attendance.exports.pdf_max_rows'))
                    <button name="format" value="pdf" class="px-3 py-1.5 rounded-lg bg-red-700 text-white">PDF</button>
                @endif
            </form>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-xs">
                    <caption class="sr-only">{{ $def['label'] }}</caption>
                    <thead class="bg-gray-50 text-left text-gray-500"><tr>@foreach ($def['columns'] as $c)<th class="px-2 py-2 whitespace-nowrap">{{ $c }}</th>@endforeach</tr></thead>
                    <tbody class="divide-y align-top">
                        @forelse ($rows as $model)
                            <tr>@foreach (\App\Services\Logs\LogRegistry::row($type, $model) as $cell)<td class="px-2 py-1 max-w-xs break-words">{{ $cell }}</td>@endforeach</tr>
                        @empty
                            <tr><td colspan="{{ count($def['columns']) }}" class="px-2 py-6 text-center text-gray-500">No entries.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $rows->links() }}
        </div>
    </div>
</x-app-layout>
