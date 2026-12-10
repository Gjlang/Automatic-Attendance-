<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Import assets (CSV)</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            @if ($result = session('result'))
                <div class="bg-white shadow rounded-xl p-4 text-sm space-y-2" role="status">
                    <p class="font-medium">{{ $result['created'] }} created, {{ $result['updated'] }} updated, {{ count($result['errors']) }} row error(s).</p>
                    @if ($result['errors'])
                        <ul class="text-red-700 list-disc ps-5">
                            @foreach ($result['errors'] as $row => $message)
                                <li>{{ $row }}: {{ $message }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            <form method="POST" action="{{ route('admin.assets.import.store') }}" enctype="multipart/form-data" class="bg-white shadow rounded-xl p-4 space-y-3">
                @csrf
                <p class="text-sm text-gray-600">
                    First row: <code>{{ implode(',', $columns) }}</code>. Missing categories are created. A row whose code already exists updates that asset.
                    Keep numbers like phone numbers as text in Excel so leading zeros are not lost.
                </p>
                <label for="file" class="sr-only">CSV file</label>
                <input id="file" type="file" name="file" accept=".csv,text/csv" required class="block text-sm">
                <div class="flex gap-3 items-center">
                    <x-primary-button>Import</x-primary-button>
                    <a href="{{ route('admin.assets.index') }}" class="text-sm text-gray-600">Back to assets</a>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
