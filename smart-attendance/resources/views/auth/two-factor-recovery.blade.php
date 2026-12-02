<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Save your recovery codes</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-md mx-auto px-4">
            <div class="bg-white shadow rounded-2xl p-6 space-y-4 text-sm">
                <p class="text-green-700 font-medium">Two-factor authentication is on.</p>
                <p>If you lose your phone, each of these codes lets you sign in once. Store them somewhere safe (a password manager).
                    <strong>They are shown only now.</strong></p>
                <div class="grid grid-cols-2 gap-2 font-mono text-center bg-gray-50 rounded-lg p-3">
                    @foreach ($codes as $code) <div>{{ $code }}</div> @endforeach
                </div>
                <a href="{{ route('dashboard') }}" class="block text-center w-full py-3 rounded-xl bg-indigo-600 text-white font-semibold">I saved them, continue</a>
            </div>
        </div>
    </div>
</x-app-layout>
