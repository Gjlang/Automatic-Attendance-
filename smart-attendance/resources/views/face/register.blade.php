<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Register your face</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-md mx-auto px-4">
            <form method="POST" action="{{ route('face.register.store') }}" enctype="multipart/form-data"
                class="bg-white shadow rounded-2xl p-6 space-y-4 text-center" x-data="faceRegister()" x-ref="form">
                @csrf
                <input type="file" name="frames[]" multiple class="hidden" x-ref="frames" accept="image/*">

                @if ($errors->any())
                    <div class="rounded-xl p-3 text-sm bg-red-100 text-red-800" role="alert">{{ $errors->first() }}</div>
                @endif

                <p class="text-sm text-gray-600">One time only. Face the camera in good light, without a mask or sunglasses.</p>

                <div class="relative mx-auto w-full max-w-xs aspect-[3/4] rounded-2xl overflow-hidden bg-gray-900">
                    <video x-ref="video" class="absolute inset-0 w-full h-full object-cover -scale-x-100" playsinline muted></video>
                    {{-- oval guide --}}
                    <div class="absolute inset-[12%_18%] rounded-[50%] border-4"
                        :class="ready ? 'border-green-400' : 'border-white/70'" aria-hidden="true"></div>
                </div>

                <div class="text-sm min-h-[1.5rem]" aria-live="polite" x-text="message"></div>

                <button type="button" x-show="error" @click="start()" class="w-full py-3 rounded-xl bg-gray-800 text-white">Try again</button>
            </form>
        </div>
    </div>

    <script>
        // Opens the front camera, waits for one clear face, takes 3 frames ~0.4 s apart and uploads them.
        // The server keeps the best frame and rejects the registration if none shows exactly one clear face.
        function faceRegister() {
            return {
                message: 'Starting camera...', ready: false, error: false, stream: null,
                init() { this.start(); },
                async start() {
                    const C = window.FaceCamera;
                    this.error = false; this.ready = false;
                    try {
                        this.stream = await C.startCamera(this.$refs.video);
                    } catch (e) {
                        this.error = true;
                        this.message = e.code === 'denied'
                            ? 'Camera is blocked. Allow the camera for this site in your browser settings, then try again.'
                            : 'Camera not available on this device.';
                        return;
                    }
                    this.message = 'Put your face inside the oval.';
                    const ok = await C.waitUntilReady(this.$refs.video, (hint) => { this.message = hint ? C.HINTS[hint] : 'Hold still...'; }, 15000);
                    if (!ok) { this.error = true; this.message = 'Could not get a clear picture. Move to brighter light and try again.'; return; }
                    this.ready = true;
                    this.message = 'Hold still...';
                    const frames = [];
                    for (let i = 0; i < 3; i++) {
                        frames.push(await C.grab(this.$refs.video, 'frame' + i + '.jpg'));
                        await new Promise((r) => setTimeout(r, 400));
                    }
                    C.stopCamera(this.stream);
                    C.setFiles(this.$refs.frames, frames);
                    this.message = 'Saving...';
                    this.$refs.form.submit();
                },
            };
        }
    </script>
</x-app-layout>
