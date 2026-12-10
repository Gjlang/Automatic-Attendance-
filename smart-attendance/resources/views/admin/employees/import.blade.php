<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Import employees from CSV</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-4">
            <div class="bg-white shadow rounded-xl p-6 space-y-3 text-sm">
                <p>First line must be a header. Columns:</p>
                <code class="block bg-gray-100 rounded p-2">{{ implode(',', $columns) }}</code>
                <p class="text-gray-600">
                    <strong>role</strong> must be an existing role name. <strong>department</strong> must already exist.
                    Imported employees get a random password and set their own with "Forgot your password?" on the login page.
                    Nothing is saved until you confirm the preview.
                </p>
            </div>

            <form method="POST" action="{{ route('admin.employees.import.preview') }}" enctype="multipart/form-data"
                class="bg-white shadow rounded-xl p-6 space-y-3">
                @csrf
                <label for="file" class="text-sm font-medium">CSV file (max 1 MB, {{ \App\Services\EmployeeImportService::MAX_ROWS }} rows)</label>
                <input id="file" type="file" name="file" accept=".csv,text/csv" class="block w-full text-sm" required>
                <x-input-error :messages="$errors->get('file')" />
                <div class="flex justify-end gap-3">
                    <a href="{{ route('admin.employees.index') }}" class="px-4 py-2 text-gray-600">Cancel</a>
                    <button class="px-5 py-2 bg-indigo-600 text-white rounded-lg">Preview</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
