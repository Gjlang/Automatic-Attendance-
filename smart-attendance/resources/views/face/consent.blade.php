<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Privacy notice: face verification</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-xl mx-auto px-4 space-y-4">
            <div class="bg-white shadow rounded-2xl p-6 space-y-4">
                <p class="text-xs text-gray-500">Version {{ $version }}</p>
                @include('privacy.face-notice')

                <form method="POST" action="{{ route('face.consent.accept') }}" class="space-y-3 border-t pt-4">
                    @csrf
                    <label class="flex items-start gap-2 text-sm">
                        <input type="checkbox" name="read_notice" value="1" class="mt-1 rounded border-gray-300" @checked($accepted)>
                        <span>I have read the notice and understand how my face and location are used.</span>
                    </label>
                    <x-input-error :messages="$errors->get('read_notice')" />
                    <button class="w-full py-3 rounded-xl bg-indigo-600 text-white font-semibold">Continue to face registration</button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
