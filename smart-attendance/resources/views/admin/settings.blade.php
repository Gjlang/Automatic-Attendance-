<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Settings</h2>
    </x-slot>

    @php($field = 'mt-1 block w-full rounded-lg border-gray-300')

    <div class="py-6">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('admin.settings.update') }}" class="bg-white shadow rounded-xl p-6 space-y-5">
                @csrf @method('PUT')

                <div>
                    <div class="font-semibold mb-2">Evening check-out</div>
                    <label class="text-sm font-medium">Check-out verification</label>
                    <select name="checkout_verification_mode" class="{{ $field }}">
                        <option value="full" @selected($values['checkout_verification_mode'] === 'full')>Full: GPS + face + liveness (recommended)</option>
                        <option value="gps_and_face" @selected($values['checkout_verification_mode'] === 'gps_and_face')>GPS + face</option>
                        <option value="gps_only" @selected($values['checkout_verification_mode'] === 'gps_only')>GPS only (allows buddy punching at check-out)</option>
                    </select>
                    <p class="text-xs text-gray-500 mt-1">Takes effect when GPS and face verification are added in Phases 3-5.</p>
                </div>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="text-sm font-medium">Update check-out window (minutes)</label>
                        <input type="number" name="checkout_update_window_minutes" value="{{ $values['checkout_update_window_minutes'] }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Minimum work minutes before check-out</label>
                        <input type="number" name="min_work_minutes" value="{{ $values['min_work_minutes'] }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Max open hours (then "missing check-out")</label>
                        <input type="number" name="max_open_hours" value="{{ $values['max_open_hours'] }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Page expiry (minutes)</label>
                        <input type="number" name="nonce_ttl_minutes" value="{{ $values['nonce_ttl_minutes'] }}" class="{{ $field }}">
                    </div>
                </div>

                <div>
                    <div class="font-semibold mb-2">Office location (used from Phase 3)</div>
                    <div class="grid sm:grid-cols-2 gap-4">
                        <div>
                            <label class="text-sm font-medium">Latitude</label>
                            <input name="office_latitude" value="{{ $values['office_latitude'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Longitude</label>
                            <input name="office_longitude" value="{{ $values['office_longitude'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Allowed radius (metres)</label>
                            <input name="gps_radius_m" value="{{ $values['gps_radius_m'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Max accepted GPS accuracy (metres)</label>
                            <input name="gps_max_accuracy_m" value="{{ $values['gps_max_accuracy_m'] }}" class="{{ $field }}">
                        </div>
                    </div>
                    <p class="text-xs text-gray-500 mt-1">Test the 5 m target at the real office before relying on it.</p>
                </div>

                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="breaks_enabled" value="1" @checked($values['breaks_enabled'])> Record lunch/other breaks (not built yet)
                </label>

                <div>
                    <label class="text-sm font-medium">Reason for change (saved in the audit log)</label>
                    <input name="reason" class="{{ $field }}" required>
                </div>

                <div class="flex justify-end">
                    <button class="px-5 py-2 bg-indigo-600 text-white rounded-lg">Save settings</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
