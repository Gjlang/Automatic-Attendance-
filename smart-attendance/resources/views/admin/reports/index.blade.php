<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Reports</h2>
    </x-slot>

    @php
        $field = 'rounded-lg border-gray-300 text-sm';
        $f = $report['raw_filters'];
        $query = fn ($format) => route('admin.reports.export', array_merge(['type' => $type, 'format' => $format], $f));
    @endphp

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <form method="GET" class="bg-white shadow rounded-xl p-4 grid grid-cols-2 md:grid-cols-7 gap-2 text-sm">
                <select name="type" class="{{ $field }} col-span-2" aria-label="Report">
                    @foreach (\App\Services\ReportService::TYPES as $key => $label)
                        <option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <input type="date" name="from" value="{{ $f['from'] }}" class="{{ $field }}" aria-label="From">
                <input type="date" name="to" value="{{ $f['to'] }}" class="{{ $field }}" aria-label="To">
                <select name="department_id" class="{{ $field }}" aria-label="Department">
                    <option value="">All departments</option>
                    @foreach ($departments as $d) <option value="{{ $d->id }}" @selected(($f['department_id'] ?? null) == $d->id)>{{ $d->name }}</option> @endforeach
                </select>
                <select name="user_id" class="{{ $field }}" aria-label="Employee">
                    <option value="">All employees</option>
                    @foreach ($employees as $e) <option value="{{ $e->id }}" @selected(($f['user_id'] ?? null) == $e->id)>{{ $e->name }}</option> @endforeach
                </select>
                <input name="status" value="{{ $f['status'] ?? '' }}" placeholder="Status, e.g. late" class="{{ $field }}" aria-label="Status">
                <button class="px-3 py-2 bg-gray-800 text-white rounded-lg md:col-start-7">Show</button>
            </form>

            <section class="bg-white shadow rounded-xl p-4 text-sm space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h3 class="font-semibold text-base">{{ $report['title'] }}</h3>
                        <div class="text-xs text-gray-500">
                            Generated {{ $report['generated_at'] }}
                            @foreach ($report['filters'] as $k => $v) &middot; {{ $k }}: {{ $v }} @endforeach
                        </div>
                    </div>
                    <div class="flex gap-2">
                        <a href="{{ $query('xlsx') }}" class="px-3 py-2 rounded-lg bg-green-700 text-white">Excel</a>
                        <a href="{{ $query('csv') }}" class="px-3 py-2 rounded-lg bg-gray-600 text-white">CSV</a>
                        <a href="{{ $query('pdf') }}" class="px-3 py-2 rounded-lg bg-red-700 text-white">PDF</a>
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    @foreach ($report['totals'] as $k => $v)
                        <div class="rounded-lg bg-gray-50 px-3 py-2"><div class="text-xs text-gray-500">{{ $k }}</div><div class="font-semibold">{{ $v }}</div></div>
                    @endforeach
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full">
                        <caption class="sr-only">{{ $report['title'] }}</caption>
                        <thead class="text-left text-gray-500 bg-gray-50"><tr>@foreach ($report['columns'] as $c)<th class="px-2 py-1">{{ $c }}</th>@endforeach</tr></thead>
                        <tbody class="divide-y">
                            @forelse ($report['rows']->take(500) as $row)
                                <tr>@foreach ($row as $cell)<td class="px-2 py-1">{{ $cell }}</td>@endforeach</tr>
                            @empty
                                <tr><td colspan="{{ count($report['columns']) }}" class="px-2 py-4 text-gray-500 text-center">No data for these filters.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($report['rows']->count() > 500)
                    <p class="text-xs text-gray-500">Showing 500 of {{ $report['rows']->count() }} rows. Export to see all.</p>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
