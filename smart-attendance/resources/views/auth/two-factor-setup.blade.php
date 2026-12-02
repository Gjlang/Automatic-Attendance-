<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Set up two-factor authentication</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-md mx-auto px-4">
            <div class="bg-white shadow rounded-2xl p-6 space-y-4 text-sm">
                <p>Your role can see personal and attendance data, so a second step is required when you sign in.</p>
                <ol class="list-decimal ml-5 space-y-1">
                    <li>Install an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password...).</li>
                    <li>Scan this code in the app.</li>
                    <li>Type the 6-digit code the app shows.</li>
                </ol>
                <div class="flex justify-center">{!! $qr !!}</div>
                <p class="text-center text-xs text-gray-500">Can't scan? Enter this key: <span class="font-mono">{{ $secret }}</span></p>
                <form method="POST" action="{{ route('two-factor.confirm') }}" class="space-y-2">
                    @csrf
                    <label for="code" class="font-medium">6-digit code</label>
                    <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus
                        class="block w-full rounded-lg border-gray-300 text-center text-2xl tracking-widest">
                    <x-input-error :messages="$errors->get('code')" />
                    <button class="w-full py-3 rounded-xl bg-indigo-600 text-white font-semibold">Turn on</button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
