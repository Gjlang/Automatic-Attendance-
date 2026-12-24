<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Check photos</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-7xl mx-auto px-4 space-y-4">
            {{-- Spot check: only the face code leaves this device, the picture stays here. Every check is logged. --}}
            <div class="bg-white shadow rounded-xl p-4 space-y-3" x-data="faceIdentify(@js(route('admin.photos.identify')))">
                <div class="flex flex-wrap items-end gap-3">
                    <div class="font-semibold text-lg mr-auto">Identify a face</div>
                    <label class="flex flex-col gap-1 text-sm">
                        <span class="text-gray-500">Check against</span>
                        <select x-model="userId" class="rounded-lg border-gray-300 text-sm">
                            <option value="">Everyone (who is this?)</option>
                            @foreach ($people as $person)
                                <option value="{{ $person->id }}">Is this {{ $person->name }}{{ $person->employee_id ? ' ('.$person->employee_id.')' : '' }}?</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="button" x-show="!on" @click="open()" class="px-4 py-2 rounded-lg bg-gray-800 text-white text-sm">Open camera</button>
                    <button type="button" x-show="on" x-cloak @click="identify()" :disabled="busy"
                        class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-semibold disabled:opacity-50">Identify</button>
                </div>
                @if ($people->isEmpty())
                    <p class="text-sm text-amber-700">No employee has a registered face yet. Register faces in Admin &gt; Employees first.</p>
                @endif

                <div class="grid grid-cols-2 gap-4" x-show="on || shot" x-cloak>
                    <figure class="space-y-1">
                        <figcaption class="text-xs font-medium text-gray-500">Camera</figcaption>
                        <div class="relative w-full max-w-xs aspect-[3/4] rounded-lg overflow-hidden bg-gray-900">
                            <video x-ref="video" x-show="!shot" class="absolute inset-0 w-full h-full object-cover -scale-x-100" playsinline muted></video>
                            <img x-show="shot" :src="shot" alt="Picture taken for the check" class="absolute inset-0 w-full h-full object-cover">
                            <div x-show="!shot" class="absolute inset-[12%_15%] rounded-[50%] border-2 border-white/70" aria-hidden="true"></div>
                        </div>
                    </figure>
                    <figure class="space-y-1" x-show="photo">
                        <figcaption class="text-xs font-medium text-gray-500">Registered photo</figcaption>
                        <img :src="photo" alt="Registered face photo" class="w-full max-w-xs aspect-[3/4] object-cover rounded-lg bg-gray-100">
                    </figure>
                </div>

                <div x-show="message" x-cloak aria-live="polite" class="rounded-lg p-3 text-sm font-medium" :class="tone" x-text="message"></div>
                <button type="button" x-show="shot" x-cloak @click="again()" class="text-sm text-indigo-600 underline">Check another face</button>
                <p class="text-xs text-gray-400">Only Super Admin and HR can use this. The picture is not uploaded or saved; each check is recorded in the access log.</p>
            </div>

            <form method="GET" class="bg-white shadow rounded-xl p-4 flex flex-wrap items-end gap-3 text-sm">
                <label class="flex flex-col gap-1">
                    <span class="text-gray-500">Date</span>
                    <input type="date" name="date" value="{{ $date }}" max="{{ today()->toDateString() }}" class="rounded-lg border-gray-300 text-sm">
                </label>
                <button class="px-4 py-2 rounded-lg bg-gray-800 text-white">Show</button>
                <p class="text-gray-500 flex-1 min-w-[16rem]">Everyone who scanned that day. Failed face checks are listed first.
                    Open <strong>Check photo</strong> to see the registered photo next to each selfie.</p>
            </form>

            <div class="bg-white shadow rounded-xl overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left text-gray-600">
                        <tr>
                            <th class="px-3 py-2">Employee</th>
                            <th class="px-3 py-2">In</th>
                            <th class="px-3 py-2">Out</th>
                            <th class="px-3 py-2">Face</th>
                            <th class="px-3 py-2"><span class="sr-only">Action</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        @forelse ($rows as $row)
                            <tr class="{{ $row['mismatch'] ? 'bg-red-50' : '' }}">
                                <td class="px-3 py-2">
                                    <div class="font-medium">{{ $row['day']->user->name }}</div>
                                    <div class="text-xs text-gray-500">{{ $row['day']->user->employee_id }}</div>
                                    @if ($row['kiosk'])<span class="badge bg-indigo-100 text-indigo-800 ring-indigo-600/30" data-testid="kiosk-badge">Kiosk: {{ $row['kiosk'] }}</span>@endif
                                </td>
                                <td class="px-3 py-2">{{ $row['day']->checkIn?->server_time?->format('H:i') ?? '–' }}</td>
                                <td class="px-3 py-2">{{ $row['day']->checkOut?->server_time?->format('H:i') ?? '–' }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    @if ($row['mismatch'])
                                        <span class="px-2 py-0.5 rounded-full text-xs font-semibold bg-red-600 text-white">Did not match</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded-full text-xs bg-green-100 text-green-800">OK</span>
                                    @endif
                                    <span class="text-xs text-gray-500 ml-1">{{ $row['photos'] }} photo{{ $row['photos'] === 1 ? '' : 's' }}@if ($row['lowest'] !== null), lowest score {{ number_format((float) $row['lowest'], 2) }}@endif</span>
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <a href="{{ route('admin.days.photos', $row['day']) }}" class="px-3 py-1.5 rounded-md bg-indigo-600 text-white text-xs font-semibold whitespace-nowrap">Check photo</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-6 text-center text-gray-500">No scans with a photo on this day.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-gray-400">A score passes at {{ number_format($threshold, 2) }} or more.</p>
        </div>
    </div>

    <script nonce="{{ Vite::cspNonce() }}">
        // Takes one picture on "Identify", makes the face code here (same model as check-in) and asks the server who it is.
        function faceIdentify(url) {
            return {
                on: false, busy: false, stream: null, shot: null, photo: null, message: '', tone: '', userId: '',
                async open() {
                    const C = window.FaceCamera;
                    C.preloadFaceModels();
                    try {
                        this.stream = await C.startCamera(this.$refs.video);
                        this.on = true;
                        this.say('Put the face inside the oval, then press Identify.', 'bg-gray-100 text-gray-700');
                    } catch (e) {
                        this.say(e.code === 'denied' ? 'Camera is blocked for this site. Allow it in the browser settings.' : 'No camera available on this device.', 'bg-red-100 text-red-800');
                    }
                },
                async identify() {
                    const C = window.FaceCamera;
                    this.busy = true;
                    this.photo = null;
                    this.say('Checking the face...', 'bg-gray-100 text-gray-700');
                    const file = await C.grab(this.$refs.video, 'check.jpg');
                    this.shot = URL.createObjectURL(file);
                    const face = await C.describeFace(file);
                    try {
                        const r = await fetch(url, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                            body: JSON.stringify({
                                face_descriptor: face.descriptor ? JSON.stringify(face.descriptor.map((v) => Math.round(v * 1e6) / 1e6)) : null,
                                face_count: face.count, face_score: Math.round(face.score * 1000) / 1000, user_id: this.userId || null,
                            }),
                        });
                        if (!r.ok) throw new Error(r.status === 429 ? 'Too many checks. Wait a minute and try again.' : 'The check failed (' + r.status + ').');
                        this.show(await r.json());
                    } catch (e) {
                        this.say(e.message, 'bg-red-100 text-red-800');
                    }
                    this.busy = false;
                },
                show(d) {
                    const who = d.name ? d.name + (d.employee_id ? ' (' + d.employee_id + ')' : '') : '';
                    const score = d.score !== null ? ' Match score ' + d.score.toFixed(2) + ', passes at ' + d.threshold.toFixed(2) + '.' : '';
                    this.photo = d.photo;
                    const [text, tone] = {
                        match: ['✅ This is ' + who + '.' + score, 'bg-green-100 text-green-800'],
                        confirmed: ['✅ Yes, this is ' + who + '.' + score, 'bg-green-100 text-green-800'],
                        not_confirmed: ['❌ No, this is NOT ' + who + '.' + score, 'bg-red-600 text-white'],
                        unknown: ['❌ Unknown person: does not match any registered employee.' + score, 'bg-red-600 text-white'],
                        unsure: ['⚠️ Not sure: looks like ' + who + ' but also like ' + d.also + '. Choose "Is this ...?" to check one person.' + score, 'bg-amber-100 text-amber-900'],
                        no_face: ['No face found. Face the camera in good light and try again.', 'bg-amber-100 text-amber-900'],
                        several: ['More than one face. Only one person in front of the camera.', 'bg-amber-100 text-amber-900'],
                        nobody_registered: ['Nobody to compare with: no registered face for this choice.', 'bg-amber-100 text-amber-900'],
                    }[d.result] || ['Unexpected result.', 'bg-red-100 text-red-800'];
                    this.say(text, tone);
                },
                again() { this.shot = null; this.photo = null; this.say('Put the face inside the oval, then press Identify.', 'bg-gray-100 text-gray-700'); },
                say(text, tone) { this.message = text; this.tone = tone; },
            };
        }
    </script>
</x-app-layout>
