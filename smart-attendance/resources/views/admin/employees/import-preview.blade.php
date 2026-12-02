<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Import preview</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-6xl mx-auto sm:px-6 lg:px-8 space-y-4">
            <div class="bg-white shadow rounded-xl p-4 text-sm">
                {{ $validCount }} of {{ count($rows) }} rows are valid.
                @if ($validCount < count($rows))
                    Rows with errors will be skipped. Fix the file and upload again to include them.
                @endif
            </div>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-500">
                        <tr>
                            <th class="px-3 py-2">Line</th>
                            @foreach (\App\Services\EmployeeImportService::COLUMNS as $col)
                                <th class="px-3 py-2">{{ $col }}</th>
                            @endforeach
                            <th class="px-3 py-2">Result</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @foreach ($rows as $row)
                            <tr class="{{ $row['errors'] ? 'bg-red-50' : '' }}">
                                <td class="px-3 py-2">{{ $row['line'] }}</td>
                                @foreach (\App\Services\EmployeeImportService::COLUMNS as $col)
                                    <td class="px-3 py-2">{{ $row['data'][$col] }}</td>
                                @endforeach
                                <td class="px-3 py-2">
                                    @if ($row['errors'])
                                        <ul class="text-red-700 list-disc ml-4">
                                            @foreach ($row['errors'] as $e) <li>{{ $e }}</li> @endforeach
                                        </ul>
                                    @else
                                        <span class="text-green-700">OK</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <form method="POST" action="{{ route('admin.employees.import.store') }}" class="flex justify-end gap-3">
                @csrf
                <a href="{{ route('admin.employees.import') }}" class="px-4 py-2 text-gray-600">Upload another file</a>
                <button class="px-5 py-2 bg-indigo-600 text-white rounded-lg disabled:opacity-50" @disabled($validCount === 0)>
                    Import {{ $validCount }} employees
                </button>
            </form>
        </div>
    </div>
</x-app-layout>
