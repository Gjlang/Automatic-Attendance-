<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Liveness test lab</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 space-y-4">
            <div class="bg-white shadow rounded-xl p-4 text-sm space-y-1">
                <p>Point the phone camera at a <strong>live face</strong>, a <strong>printed photo</strong>, a <strong>photo on another phone's screen</strong>
                    and a <strong>video on a screen</strong>. Run each several times. Live faces must score clearly above the minimum
                    ({{ $minScore }}), the others clearly below. Driver: <strong>{{ $driver }}</strong>. Frames are not stored; every result is logged.</p>
            </div>

            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('admin.liveness-lab.run') }}" enctype="multipart/form-data"
                class="bg-white shadow rounded-xl p-4 space-y-3 text-sm" x-data="labCapture()" x-ref="form">
                @csrf
                <input type="file" name="frames[]" multiple class="hidden" x-ref="frames">
                <div class="grid sm:grid-cols-3 gap-2">
                    <label>Sample
                        <select name="sample_type" class="{{ $field }} w-full">
                            @foreach (\App\Models\LivenessLabTest::SAMPLE_TYPES as $type)
                                <option value="{{ $type }}">{{ str_replace('_', ' ', $type) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>Challenge
                        <select name="challenge" x-model="challenge" class="{{ $field }} w-full">
                            <option value="none">none</option>
                            <option value="blink">blink</option>
                            <option value="turn_head">turn head</option>
                        </select>
                    </label>
                    <label>Note <input name="note" placeholder="phone model, light" class="{{ $field }} w-full"></label>
                </div>
                <div class="relative mx-auto w-48 aspect-[3/4] rounded-xl overflow-hidden bg-gray-900">
                    <video x-ref="video" class="absolute inset-0 w-full h-full object-cover" playsinline muted></video>
                </div>
                <div x-text="message" aria-live="polite"></div>
                <button type="button" @click="run()" :disabled="busy" class="px-4 py-2 bg-indigo-600 text-white rounded-lg disabled:opacity-50">Capture burst and test</button>
            </form>

            @if ($last)
                <div class="rounded-xl p-4 text-sm {{ $last->passed ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800' }}">
                    <strong>{{ str_replace('_', ' ', $last->sample_type) }}</strong>: score {{ $last->score ?? '-' }}
                    &middot; {{ $last->passed === null ? 'service unavailable' : ($last->passed ? 'PASSED' : 'FAILED') }}
                    @if ($last->reason) &middot; {{ $last->reason }} @endif
                    <pre class="text-xs mt-2 whitespace-pre-wrap">{{ json_encode($last->signals, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                </div>
            @endif

            <div class="bg-white shadow rounded-xl p-4 text-sm">
                <div class="font-semibold mb-2">Scores by sample type</div>
                <div class="overflow-x-auto"><table class="w-full text-left">
                    <caption class="sr-only">Liveness scores measured in the lab</caption>
                    <thead class="text-gray-500"><tr><th>Sample</th><th>Tests</th><th>Min</th><th>Avg</th><th>Max</th></tr></thead>
                    <tbody>
                        @forelse ($summary as $row)
                            <tr>
                                <td>{{ str_replace('_', ' ', $row->sample_type) }}</td><td>{{ $row->n }}</td>
                                <td>{{ number_format($row->min_score, 2) }}</td><td>{{ number_format($row->avg_score, 2) }}</td><td>{{ number_format($row->max_score, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-gray-500 py-2">No tests yet.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
                <p class="text-xs text-gray-500 mt-2">Pick the minimum score between the highest spoof score and the lowest live score, closer to the spoofs if false rejections are acceptable.</p>
            </div>

            <div class="bg-white shadow rounded-xl p-4 text-sm">
                <div class="font-semibold mb-2">Recent tests</div>
                @foreach ($recent as $t)
                    <div class="flex flex-wrap gap-3 py-1 border-b last:border-0">
                        <span class="w-36">{{ $t->created_at->uiDateTime() }}</span>
                        <span class="w-28">{{ str_replace('_', ' ', $t->sample_type) }}</span>
                        <span>{{ $t->score ?? '-' }}</span>
                        <span class="text-gray-500">{{ $t->challenge }} {{ $t->reason }} {{ $t->note }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <script nonce="{{ Vite::cspNonce() }}">
        function labCapture() {
            return {
                challenge: 'none', message: '', busy: false,
                async run() {
                    const C = window.FaceCamera;
                    this.busy = true;
                    try {
                        const stream = await C.startCamera(this.$refs.video);
                        this.message = this.challenge === 'blink' ? 'Blink now...' : (this.challenge === 'turn_head' ? 'Turn the head slowly...' : 'Hold still...');
                        await new Promise((r) => setTimeout(r, 700));
                        const frames = [];
                        for (let i = 0; i < 4; i++) {
                            frames.push(await C.grab(this.$refs.video, 'frame' + i + '.jpg'));
                            await new Promise((r) => setTimeout(r, 450));
                        }
                        C.stopCamera(stream);
                        C.setFiles(this.$refs.frames, frames);
                        this.message = 'Testing...';
                        this.$refs.form.submit();
                    } catch (e) {
                        this.message = 'Camera not available: ' + (e.code || e.message);
                        this.busy = false;
                    }
                },
            };
        }
    </script>
</x-app-layout>
