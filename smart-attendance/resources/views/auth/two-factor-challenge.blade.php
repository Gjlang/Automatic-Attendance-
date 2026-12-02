<x-guest-layout>
    <div class="space-y-4 text-sm" x-data="{ recovery: false }">
        <p x-show="!recovery">Enter the 6-digit code from your authenticator app.</p>
        <p x-show="recovery" x-cloak>Enter one of your recovery codes.</p>
        <form method="POST" action="{{ route('two-factor.verify') }}" class="space-y-3">
            @csrf
            <div x-show="!recovery">
                <label for="code" class="sr-only">Code</label>
                <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" autofocus
                    class="block w-full rounded-lg border-gray-300 text-center text-2xl tracking-widest" :disabled="recovery">
            </div>
            <div x-show="recovery" x-cloak>
                <label for="recovery_code" class="sr-only">Recovery code</label>
                <input id="recovery_code" name="recovery_code" placeholder="XXXXX-XXXXX" class="block w-full rounded-lg border-gray-300 text-center font-mono" :disabled="!recovery">
            </div>
            <x-input-error :messages="$errors->get('code')" />
            <x-primary-button class="w-full justify-center">Continue</x-primary-button>
        </form>
        <button type="button" class="underline text-gray-600" @click="recovery = !recovery"
            x-text="recovery ? 'Use the authenticator app' : 'Lost your phone? Use a recovery code'"></button>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button class="text-gray-500 underline">Sign out</button>
        </form>
    </div>
</x-guest-layout>
