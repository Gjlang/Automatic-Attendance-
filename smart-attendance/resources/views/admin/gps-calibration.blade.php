<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">GPS calibration</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-2xl mx-auto px-4 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <div class="bg-white shadow rounded-xl p-4 text-sm space-y-1">
                <div class="font-semibold">Current values</div>
                <div>Office point: {{ $current['office_latitude'] !== null ? $current['office_latitude'].', '.$current['office_longitude'] : 'not set' }}</div>
                <div>Radius {{ $current['gps_radius_m'] }} m &middot; max accuracy {{ $current['gps_max_accuracy_m'] }} m</div>
            </div>

            {{-- Recorder: runs on the phone, readings stay in the page until you press Analyse. --}}
            <form method="POST" action="{{ route('admin.gps-calibration.analyze') }}" class="bg-white shadow rounded-xl p-4 space-y-3 text-sm"
                x-data="gpsRecorder()">
                @csrf
                <input type="hidden" name="readings" :value="JSON.stringify(readings)">
                <p>Stand at the office entrance (or the spot you are testing) with the phone you will use. Keep the page open.</p>
                <div class="flex flex-wrap gap-2 items-center">
                    <label>Spot name <input name="label" placeholder="Entrance" class="{{ $field }}"></label>
                    <label>Readings <input type="number" x-model.number="target" min="3" max="200" class="{{ $field }} w-24"></label>
                </div>
                <div aria-live="polite">
                    <span x-text="readings.length"></span> / <span x-text="target"></span> readings
                    <span x-show="last !== null">&middot; last accuracy <span x-text="last"></span> m</span>
                    <span x-show="error" class="text-red-700" x-text="error"></span>
                </div>
                <div class="flex gap-2">
                    <button type="button" @click="start()" x-show="!running" class="px-4 py-2 bg-gray-800 text-white rounded-lg">Start recording</button>
                    <button type="button" @click="stop()" x-show="running" class="px-4 py-2 bg-gray-500 text-white rounded-lg">Stop</button>
                    <button type="submit" :disabled="readings.length < 3" class="px-4 py-2 bg-indigo-600 text-white rounded-lg disabled:opacity-50">Analyse</button>
                </div>
            </form>

            @if ($analysis)
                <div class="bg-white shadow rounded-xl p-4 text-sm space-y-3">
                    <div class="font-semibold">Result {{ $label ? '· '.$label : '' }} ({{ $analysis['count'] }} readings)</div>
                    <table class="w-full text-left">
                        <thead class="text-gray-500"><tr><th></th><th>Min</th><th>Avg</th><th>Max</th></tr></thead>
                        <tbody>
                            <tr><td>Reported accuracy (m)</td><td>{{ $analysis['accuracy']['min'] }}</td><td>{{ $analysis['accuracy']['avg'] }}</td><td>{{ $analysis['accuracy']['max'] }}</td></tr>
                            @if ($analysis['error'])
                                <tr><td>Distance from office point (m)</td><td>{{ $analysis['error']['min'] }}</td><td>{{ $analysis['error']['avg'] }}</td><td>{{ $analysis['error']['max'] }}</td></tr>
                            @endif
                        </tbody>
                    </table>
                    @unless ($analysis['office_configured'])
                        <p class="text-amber-700">No office point yet, so the radius suggestion is based on accuracy only. Set the office point first, then measure again.</p>
                    @endunless

                    <form method="POST" action="{{ route('admin.gps-calibration.apply') }}" class="border-t pt-3 grid sm:grid-cols-3 gap-2">
                        @csrf
                        <label>Radius (m) <input type="number" name="gps_radius_m" value="{{ $analysis['recommended']['gps_radius_m'] }}" class="{{ $field }} w-full"></label>
                        <label>Max accuracy (m) <input type="number" name="gps_max_accuracy_m" value="{{ $analysis['recommended']['gps_max_accuracy_m'] }}" class="{{ $field }} w-full"></label>
                        <label>Reason <input name="reason" required placeholder="Calibrated at entrance" class="{{ $field }} w-full"></label>
                        <button class="sm:col-span-3 px-4 py-2 bg-indigo-600 text-white rounded-lg">Apply recommended thresholds</button>
                    </form>

                    <form method="POST" action="{{ route('admin.gps-calibration.office') }}" class="border-t pt-3 space-y-2">
                        @csrf
                        <div class="font-medium">Use my current location as office point</div>
                        <div>Average of these readings: {{ $analysis['centroid']['lat'] }}, {{ $analysis['centroid']['lng'] }}</div>
                        <input type="hidden" name="latitude" value="{{ $analysis['centroid']['lat'] }}">
                        <input type="hidden" name="longitude" value="{{ $analysis['centroid']['lng'] }}">
                        <input name="reason" required placeholder="Reason (required)" class="{{ $field }} w-full">
                        <label class="flex items-center gap-2"><input type="checkbox" name="confirm" value="1" class="rounded"> I am standing at the office point now</label>
                        <button class="px-4 py-2 bg-gray-800 text-white rounded-lg">Save office point</button>
                    </form>
                </div>
            @endif
        </div>
    </div>

    <script>
        function gpsRecorder() {
            return {
                target: 20, readings: [], last: null, running: false, watch: null, error: '',
                start() {
                    if (!navigator.geolocation) { this.error = 'Location is not available in this browser.'; return; }
                    this.readings = []; this.error = ''; this.running = true;
                    this.watch = navigator.geolocation.watchPosition((p) => {
                        this.readings.push({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy });
                        this.last = Math.round(p.coords.accuracy);
                        if (this.readings.length >= this.target) this.stop();
                    }, (err) => { this.error = err.message; this.stop(); }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
                },
                stop() { if (this.watch !== null) navigator.geolocation.clearWatch(this.watch); this.watch = null; this.running = false; },
            };
        }
    </script>
</x-app-layout>
