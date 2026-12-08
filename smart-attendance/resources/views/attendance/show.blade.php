<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Attendance</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-md mx-auto px-4">
            @if (session('attendance_flash'))
                @php($flash = session('attendance_flash'))
                <div class="mb-4 rounded-xl p-4 text-sm
                    {{ $flash['kind'] === 'success' ? 'bg-green-100 text-green-800' : '' }}
                    {{ in_array($flash['kind'], ['error', 'rejected', 'location_denied']) ? 'bg-red-100 text-red-800' : '' }}
                    {{ in_array($flash['kind'], ['info', 'confirm', 'no_checkin', 'retry', 'pending']) ? 'bg-amber-100 text-amber-800' : '' }}"
                    role="status">
                    <span x-data="attemptPoller({{ (int) ($flash['verify_attempt'] ?? 0) }}, @js($flash['message']))" x-text="text">{{ $flash['message'] }}</span>
                </div>
            @endif
            @if ($errors->any())
                <div class="mb-4 rounded-xl p-4 text-sm bg-red-100 text-red-800" role="alert">
                    {{-- Burst frames are part of the photo: their errors must not read as a location problem. --}}
                    {{ $errors->hasAny(['selfie', 'frames', 'frames.*']) ? 'The selfie could not be used. Please try again.' : 'Something went wrong with the location data. Please reload the page and try again.' }}
                </div>
            @endif

            @if ($retake)
                <div class="mb-4 rounded-xl p-4 text-sm bg-amber-100 text-amber-900" role="status">
                    HR asked you to scan again for your {{ $retake->type === 'in' ? 'check-in' : 'check-out' }} of
                    {{ $retake->server_time->format('d M H:i') }}: "{{ $retake->review_comment }}"
                </div>
            @endif

            <div class="bg-white shadow rounded-2xl p-6 text-center space-y-4">
                <div class="text-sm text-gray-500">{{ now()->format('l, d M Y') }}</div>
                <div id="clock" class="text-5xl font-semibold tracking-tight">{{ now()->format('H:i') }}</div>
                <div class="text-gray-700">{{ auth()->user()->name }}</div>
                @if ($shift['start'])
                    <div class="text-xs text-gray-500">
                        Working hours {{ $shift['start']->format('H:i') }} - {{ $shift['end']->format('H:i') }}
                        &middot; late after {{ $shift['start']->copy()->addMinutes($graceMinutes)->format('H:i') }} (Malaysia time)
                    </div>
                @endif

                @if ($state['mode'] === 'checkin' && $state['no_checkin_warning'])
                    <div class="rounded-xl bg-amber-50 text-amber-800 text-sm p-3">
                        No check-in found today. If you forgot to check in this morning,
                        <a href="{{ route('corrections.index') }}" class="underline font-medium">request a correction</a>
                        instead of checking in now.
                    </div>
                @elseif ($state['mode'] === 'checkin')
                    <div class="text-gray-500 text-sm">Not checked in yet today.</div>
                @elseif ($state['mode'] === 'checkout')
                    <div class="text-gray-500 text-sm">
                        Checked in at <strong class="{{ $state['day']->day_status === 'late' ? 'text-red-600' : '' }}">{{ $state['day']->opened_at->format('H:i') }}</strong>
                        @if ($state['day']->day_status === 'late') <span class="ml-1 px-2 py-0.5 rounded-full bg-red-600 text-white text-xs font-semibold">LATE</span> @endif
                        @if ($state['day']->expected_end_at)
                            &middot; work ends {{ $state['day']->expected_end_at->format('H:i') }}
                        @endif
                    </div>
                @else
                    <div class="text-gray-500 text-sm">
                        In <span class="{{ $state['day']->day_status === 'late' ? 'text-red-600 font-semibold' : '' }}">{{ $state['day']->opened_at->format('H:i') }}</span>
                        @if ($state['day']->day_status === 'late') <span class="ml-1 px-2 py-0.5 rounded-full bg-red-600 text-white text-xs font-semibold">LATE</span> @endif
                        &middot; Out {{ $state['day']->closed_at->format('H:i') }}
                        ({{ intdiv((int) $state['day']->total_minutes, 60) }}h {{ ((int) $state['day']->total_minutes) % 60 }}m)
                    </div>
                @endif

                @if ($state['mode'] !== 'done' || $state['can_update'])
                    <form method="POST" action="{{ route('attendance.store') }}" class="space-y-3" enctype="multipart/form-data"
                        x-data="gpsCapture({{ (int) $gpsMaxAccuracy }})" @if ($perfTiming) @submit="window.FaceCamera.fillTiming($el)" @endif>
                        @csrf
                        <input type="hidden" name="nonce" value="{{ $nonce }}">
                        @if ($perfTiming)
                            {{-- Admin > Settings > timing: page timings in ms, numbers only (no photo, score or location). --}}
                            <input type="hidden" name="client_timing">
                        @endif
                        <input type="hidden" name="device_time" id="device_time">
                        <input type="hidden" name="gps_readings" :value="JSON.stringify(readings)">
                        <input type="hidden" name="gps_error" :value="error">

                        {{-- Step 1: location (captured automatically, no button) --}}
                        <div class="rounded-xl border p-3 text-sm text-left space-y-1" aria-live="polite">
                            <template x-if="status === 'locating'">
                                <div>
                                    <div class="font-medium">Finding your location...</div>
                                    <div class="text-gray-500" x-show="best !== null">Accuracy <span x-text="Math.round(best)"></span> m (need {{ (int) $gpsMaxAccuracy }} m or better). Please wait...</div>
                                </div>
                            </template>
                            <template x-if="status === 'ready'">
                                <div class="text-green-700 font-medium">Location ready &middot; accuracy <span x-text="Math.round(best)"></span> m</div>
                            </template>
                            <template x-if="status === 'poor'">
                                <div class="text-amber-700">
                                    <div class="font-medium">Weak GPS &middot; accuracy <span x-text="Math.round(best)"></span> m</div>
                                    <div>Move near a window, check <strong>Precise location</strong> is on for this browser, then tap <button type="button" class="underline" @click="restart()">Try again</button>.
                                        You can still send it; after {{ $gpsMaxAttempts }} weak tries HR reviews it.</div>
                                </div>
                            </template>
                            <template x-if="status === 'denied'">
                                <div class="text-red-700 space-y-2">
                                    <div class="font-medium">Location is blocked. Attendance needs your location.</div>
                                    <div><strong>iPhone (Safari):</strong> tap <em>aA</em> in the address bar &rarr; Website Settings &rarr; Location &rarr; Allow.
                                        Also check Settings &rarr; Privacy &amp; Security &rarr; Location Services is on, and Safari Websites is set to "While Using".</div>
                                    <div><strong>Android (Chrome):</strong> tap the icon left of the address &rarr; Permissions &rarr; Location &rarr; Allow.
                                        Also turn on Location in the quick settings.</div>
                                    <button type="button" class="underline" @click="location.reload()">I allowed it, reload</button>
                                </div>
                            </template>
                            <template x-if="status === 'timeout' || status === 'unavailable'">
                                <div class="text-amber-700">
                                    <div class="font-medium" x-text="status === 'timeout' ? 'Location took too long.' : 'Location is not available on this phone right now.'"></div>
                                    <div>Turn on Location / GPS and <button type="button" class="underline" @click="restart()">try again</button>.
                                        If it keeps failing, send it anyway: HR will review it.</div>
                                </div>
                            </template>
                        </div>

                        {{-- Step 2: selfie (front camera, the employee taps "Take photo"). Nested scope: sees GPS state too. --}}
                        <div x-data="selfieCapture({{ $faceRequired ? 'true' : 'false' }}, @js($livenessRequired ? $challenge : 'none'), {{ $livenessRequired ? 'true' : 'false' }})" class="space-y-3">
                        <input type="file" name="selfie" class="hidden" x-ref="selfie" accept="image/*">
                        <input type="file" name="frames[]" multiple class="hidden" x-ref="frames" accept="image/*">
                        <input type="hidden" name="camera_error" :value="cameraError">
                        @if ($faceRequired)
                            <div class="rounded-xl border p-3 text-sm space-y-2" aria-live="polite">
                                <div class="relative mx-auto w-40 aspect-[3/4] rounded-xl overflow-hidden bg-gray-900" x-show="!taken && !cameraError">
                                    <video x-ref="video" class="absolute inset-0 w-full h-full object-cover -scale-x-100" playsinline muted></video>
                                    <div class="absolute inset-[12%_15%] rounded-[50%] border-2 border-white/70" aria-hidden="true"></div>
                                </div>
                                {{-- The selfie stays on screen until the scan is sent. One picture per scan: no retake. --}}
                                <div class="relative mx-auto w-40 aspect-[3/4] rounded-xl overflow-hidden ring-4 ring-green-500" x-show="preview" x-cloak>
                                    <img :src="preview" alt="Your selfie" class="absolute inset-0 w-full h-full object-cover -scale-x-100">
                                </div>
                                <button type="button" x-show="ready && !taken && !cameraError" x-cloak @click="snap()" :disabled="snapping"
                                    class="w-full max-w-xs mx-auto block py-3 rounded-xl bg-gray-900 text-white font-semibold disabled:opacity-50">
                                    <span x-text="snapping ? 'Taking photo...' : 'Take photo'">Take photo</span>
                                </button>
                                <div x-show="taken" class="text-green-700 font-medium">Selfie taken. Now press the button below.</div>
                                <div x-text="message" :class="cameraError ? 'text-amber-700' : 'text-gray-600'"></div>
                                <button type="button" x-show="cameraError" @click="retryCamera()" class="underline text-gray-600">Try the camera again</button>
                            </div>
                        @endif

                        @if ($state['mode'] === 'done')
                            <input type="hidden" name="action" value="update">
                        @endif

                        @if ($state['mode'] === 'checkin' && $state['no_checkin_warning'])
                            <label class="flex items-center justify-center gap-2 text-sm text-gray-700">
                                <input type="checkbox" name="confirm" value="1" class="rounded border-gray-300">
                                I am starting work now
                            </label>
                        @endif

                        @if ($state['mode'] === 'checkout' && $state['needs_confirm'])
                            <label class="flex items-center justify-center gap-2 text-sm text-gray-700">
                                <input type="checkbox" name="confirm" value="1" class="rounded border-gray-300">
                                Yes, I am leaving now
                            </label>
                        @endif

                        {{-- Two buttons; only the one that applies right now is enabled. The server decides in/out from the open day. --}}
                        @php($canIn = $state['mode'] === 'checkin')
                        <div class="grid grid-cols-2 gap-3">
                            <button type="submit" @if (! $canIn) disabled @endif :disabled="{{ $canIn ? 'false' : 'true' }} || !canSubmit || !selfieDone" @click="sending = true"
                                class="py-4 rounded-xl text-white text-lg font-semibold bg-indigo-600 hover:bg-indigo-700 disabled:opacity-40">
                                Check in
                            </button>
                            <button type="submit" @if ($canIn) disabled @endif :disabled="{{ $canIn ? 'true' : 'false' }} || !canSubmit || !selfieDone" @click="sending = true"
                                class="py-4 rounded-xl text-white text-lg font-semibold bg-emerald-600 hover:bg-emerald-700 disabled:opacity-40">
                                {{ $state['mode'] === 'done' ? 'Update check-out' : 'Check out' }}
                            </button>
                        </div>
                        <div x-show="sending" class="text-sm text-gray-500">Verifying...</div>
                        </div>
                    </form>
                @else
                    <div class="text-sm text-gray-500">You are done for today. See you tomorrow.</div>
                @endif

                @if ($state['mode'] === 'checkout' && $state['breaks_enabled'])
                    <form method="POST" action="{{ route('attendance.break') }}">
                        @csrf
                        <input type="hidden" name="nonce" value="{{ $nonce }}">
                        @if ($state['open_break'])
                            <div class="text-sm text-amber-700 mb-2">On break since {{ $state['open_break']->started_at->format('H:i') }}</div>
                            <input type="hidden" name="break" value="end">
                            <button class="w-full py-3 rounded-xl border-2 border-amber-500 text-amber-700 font-semibold">End break</button>
                        @else
                            <input type="hidden" name="break" value="start">
                            <button class="w-full py-3 rounded-xl border-2 border-gray-300 text-gray-700 font-semibold">Start break</button>
                        @endif
                    </form>
                @endif

                <div class="flex justify-center gap-4 text-sm">
                    <a href="{{ route('attendance.mine') }}" class="text-indigo-600">My attendance</a>
                    <a href="{{ route('corrections.index') }}" class="text-indigo-600">Request a correction</a>
                </div>

                <p class="text-xs text-gray-400">
                    Your location and face are checked on the server. A failed check goes to HR review, never "absent".
                </p>
            </div>

            {{-- "Add to home screen" hint. Hidden once the app runs installed (standalone). --}}
            <div x-data="installHint()" x-show="show" x-cloak class="mt-4 bg-white shadow rounded-2xl p-4 text-sm text-gray-700 space-y-2">
                <div class="font-semibold">Add {{ config('app.name') }} to your home screen</div>
                <p x-show="ios">Tap the Share button in Safari, then <strong>Add to Home Screen</strong>.</p>
                <p x-show="!ios && !prompt">Open the browser menu and choose <strong>Install app</strong> or <strong>Add to Home screen</strong>.</p>
                <div class="flex gap-2">
                    <button x-show="prompt" @click="install()" class="px-4 py-2 rounded-lg bg-indigo-600 text-white">Install</button>
                    <button @click="dismiss()" class="px-4 py-2 rounded-lg text-gray-500">Not now</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Fast: the first reading within the accuracy limit is used at once, and a position the phone found in the
        // last 30 s counts (often instant). Otherwise waits at most 8 s and sends the best it got.
        // Sends the 10 best readings; the server picks one and computes the distance.
        function gpsCapture(maxAccuracy) {
            return {
                status: 'locating', readings: [], best: null, error: '', done: false, watch: null, timer: null,
                init() { this.start(); },
                start() {
                    if (!navigator.geolocation) { this.fail('unavailable'); return; }
                    this.watch = navigator.geolocation.watchPosition((p) => {
                        this.readings.push({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy });
                        this.readings = this.readings.sort((a, b) => a.accuracy - b.accuracy).slice(0, 10); // server takes max 10
                        this.best = this.readings[0].accuracy;
                        if (this.best <= maxAccuracy) this.finish(); // good enough: no need to wait
                    }, (err) => {
                        if (this.readings.length) { this.finish(); return; }
                        this.fail(err.code === 1 ? 'denied' : (err.code === 3 ? 'timeout' : 'unavailable'));
                    }, { enableHighAccuracy: true, timeout: 8000, maximumAge: 30000 });
                    this.timer = setTimeout(() => { if (this.readings.length) this.finish(); else this.fail('timeout'); }, 8000);
                },
                stop() {
                    if (this.watch !== null) { navigator.geolocation.clearWatch(this.watch); this.watch = null; }
                    clearTimeout(this.timer);
                },
                finish() { this.stop(); this.done = true; this.status = this.best <= maxAccuracy ? 'ready' : 'poor'; },
                fail(code) { this.stop(); this.error = code; this.status = code; },
                restart() { this.stop(); Object.assign(this, { status: 'locating', readings: [], best: null, error: '', done: false }); this.start(); },
                get canSubmit() { return this.done || this.status === 'timeout' || this.status === 'unavailable'; },
            };
        }

        // Opens the front camera; the employee taps "Take photo".
        // Camera blocked or missing: the scan can still be sent and goes to HR review (pending_camera_unavailable).
        // Liveness burst: the selfie plus 3 more frames over ~1.5 s (passive liveness). If the server issued a challenge
        // for this attempt (tied to the nonce), the employee is asked to blink / turn the head while the burst is taken.
        function selfieCapture(required, challenge, burst) {
            return {
                taken: false, preview: null, cameraError: '', message: required ? 'Starting camera...' : '', stream: null, sending: false,
                ready: false, snapping: false, misses: 0,
                get selfieDone() { return !required || this.taken || this.cameraError !== ''; },
                init() { if (required) { window.FaceCamera.preloadFaceModels(); this.capture(); } },
                async capture() {
                    const C = window.FaceCamera;
                    try {
                        this.stream = await C.startCamera(this.$refs.video);
                    } catch (e) {
                        this.cameraError = e.code || 'unavailable';
                        this.message = e.code === 'denied'
                            ? 'Camera is blocked. Allow the camera for this site, then tap "Try the camera again". You can still send: HR will review it.'
                            : 'Camera not available. You can still send: HR will review it.';
                        return;
                    }
                    this.ready = true;
                    this.message = 'Put your face inside the oval in good light, hold still, then tap "Take photo".';
                },
                // Manual shutter. One photo per scan: it can be taken again only when no single face was found in it
                // (at most twice; after that it is sent anyway and the server / HR decide, so nobody gets stuck).
                async snap() {
                    const C = window.FaceCamera;
                    this.snapping = true;
                    C.mark('tap');
                    const size = [this.$refs.video.videoWidth, this.$refs.video.videoHeight];
                    const frames = [await C.grab(this.$refs.video, 'selfie.jpg', size)];
                    if (burst) {
                        this.message = { blink: 'Blink now', turn_head: 'Turn your head slightly to one side' }[challenge] || 'Hold still...';
                        for (let i = 1; i < 4; i++) {
                            await new Promise((r) => setTimeout(r, 450));
                            frames.push(await C.grab(this.$refs.video, 'frame' + i + '.jpg', size));
                        }
                    }
                    C.mark('burst_done');
                    // Face code made on the phone; the server compares it with the registered one and decides.
                    this.message = 'Checking your face...';
                    const face = await C.describeFace(frames[0]);
                    C.mark('face_done');
                    if (face.count !== 1 && this.misses < 2) {
                        this.misses++;
                        this.snapping = false;
                        this.message = (face.count > 1 ? 'More than one face in the photo. Only you, please.' : 'No face found in the photo. Face the camera in good light.')
                            + ' Tap "Take photo" again.';
                        return;
                    }
                    C.setFaceFields(this.$el.closest('form'), face);
                    C.setFiles(this.$refs.selfie, [frames[0]]);
                    this.preview = URL.createObjectURL(frames[0]);
                    C.setFiles(this.$refs.frames, frames.slice(1));
                    C.stopCamera(this.stream);
                    this.taken = true;
                    this.snapping = false;
                    this.message = '';
                },
                // Only for a blocked / missing camera. A selfie that was taken cannot be replaced.
                retryCamera() { if (this.taken) return; Object.assign(this, { cameraError: '', message: 'Starting camera...' }); this.capture(); },
            };
        }

        // Shown after a scan when the face service was slow: asks the server every 3 s for the final result.
        function attemptPoller(attemptId, initial) {
            return {
                text: initial,
                init() {
                    if (!attemptId) return;
                    this.text = 'Verifying your face...';
                    let tries = 0;
                    const tick = async () => {
                        tries++;
                        try {
                            const r = await fetch('/attendance/attempts/' + attemptId + '/status', { headers: { Accept: 'application/json' } });
                            const data = await r.json();
                            if (data.done) { this.text = data.message; return; }
                        } catch (e) {}
                        if (tries < 40) setTimeout(tick, 3000); else this.text = initial;
                    };
                    tick();
                },
            };
        }

        function installHint() {
            const standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
            let dismissed = false;
            try { dismissed = localStorage.getItem('install_hint_dismissed') === '1'; } catch (e) {}
            return {
                show: !standalone && !dismissed,
                ios: /iphone|ipad|ipod/i.test(navigator.userAgent),
                prompt: null,
                init() { window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); this.prompt = e; }); },
                async install() { this.prompt.prompt(); await this.prompt.userChoice; this.dismiss(); },
                dismiss() { this.show = false; try { localStorage.setItem('install_hint_dismissed', '1'); } catch (e) {} },
            };
        }
    </script>

    <script>
        (function () {
            const clock = document.getElementById('clock');
            const dt = document.getElementById('device_time');
            function tick() {
                const d = new Date();
                if (clock) clock.textContent = d.toLocaleTimeString('en-GB', {hour: '2-digit', minute: '2-digit', hour12: false, timeZone: @js(config('app.timezone'))});
                if (dt) dt.value = d.toISOString();
            }
            tick();
            setInterval(tick, 15000);
        })();
    </script>
</x-app-layout>
