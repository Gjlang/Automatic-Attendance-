<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Leave types</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')
    <div class="py-6">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin._settings-tabs')
            <x-flash />

            <div class="bg-white shadow rounded-xl p-4 text-sm" data-testid="leave-types">
                <p class="text-gray-600">Click a type to switch it on or off. Switched-off types are hidden from new leave forms; old records keep them.</p>
                <div class="mt-3 space-y-3">
                    @if ($leaveTypes->isEmpty())
                        <p class="text-gray-600">Using the built-in types ({{ implode(', ', $typeChoices) }}). Adding a type copies these in so you can switch any of them off.</p>
                    @else
                        <div class="flex flex-wrap gap-2">
                            @foreach ($leaveTypes as $t)
                                <form method="POST" action="{{ route('admin.leave-types.toggle', $t) }}">
                                    @csrf
                                    <button class="px-3 py-1 rounded-full border {{ $t->active ? 'bg-green-50 border-green-300' : 'bg-gray-100 text-gray-500 line-through' }}"
                                        title="{{ $t->active ? 'Switch off' : 'Switch on' }}">{{ $t->name }} ({{ $t->key }})</button>
                                </form>
                            @endforeach
                        </div>
                    @endif
                    <form method="POST" action="{{ route('admin.leave-types.store') }}" class="flex flex-wrap gap-2">
                        @csrf
                        <input name="key" placeholder="key, e.g. maternity" maxlength="20" pattern="[a-z0-9_]+" class="{{ $field }}" required aria-label="Type key">
                        <input name="name" placeholder="Name shown to staff" maxlength="60" class="{{ $field }} flex-1" required aria-label="Type name">
                        <button class="px-4 py-2 bg-gray-800 text-white rounded-lg">Add type</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
