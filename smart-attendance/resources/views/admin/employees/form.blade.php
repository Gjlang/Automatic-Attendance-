<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ $employee->exists ? 'Edit employee' : 'Add employee' }}
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            <form method="POST"
                action="{{ $employee->exists ? route('admin.employees.update', $employee) : route('admin.employees.store') }}"
                class="bg-white shadow rounded-xl p-6 space-y-4" enctype="multipart/form-data">
                @csrf
                @if ($employee->exists) @method('PUT') @endif

                @php
                    $field = 'mt-1 block w-full rounded-lg border-gray-300';
                @endphp

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="text-sm font-medium">Name</label>
                        <input name="name" value="{{ old('name', $employee->name) }}" class="{{ $field }}" required>
                        <x-input-error :messages="$errors->get('name')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Employee ID</label>
                        <input name="employee_id" value="{{ old('employee_id', $employee->employee_id) }}" class="{{ $field }}" required>
                        <x-input-error :messages="$errors->get('employee_id')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Email</label>
                        <input type="email" name="email" value="{{ old('email', $employee->email) }}" class="{{ $field }}" required>
                        <x-input-error :messages="$errors->get('email')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Position</label>
                        <input name="position" value="{{ old('position', $employee->position) }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Department</label>
                        <select name="department_id" class="{{ $field }}">
                            <option value="">-</option>
                            @foreach ($departments as $d)
                                <option value="{{ $d->id }}" @selected(old('department_id', $employee->department_id) == $d->id)>{{ $d->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-medium">Work schedule</label>
                        <select name="work_schedule_id" class="{{ $field }}">
                            <option value="">Default schedule</option>
                            @foreach ($schedules as $s)
                                <option value="{{ $s->id }}" @selected(old('work_schedule_id', $employee->work_schedule_id) == $s->id)>
                                    {{ $s->name }} ({{ substr($s->start_time, 0, 5) }}-{{ substr($s->end_time, 0, 5) }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-medium">Role</label>
                        <select name="role" class="{{ $field }}">
                            @foreach ($roles as $r)
                                <option value="{{ $r }}" @selected(old('role', $currentRole) === $r)>{{ $r }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('role')" class="mt-1" />
                    </div>
                    <div>
                        <label class="text-sm font-medium">Status</label>
                        <select name="status" class="{{ $field }}">
                            <option value="active" @selected(old('status', $employee->status) === 'active')>Active</option>
                            <option value="inactive" @selected(old('status', $employee->status) === 'inactive')>Inactive (cannot check in)</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="text-sm font-medium">
                        Password {{ $employee->exists ? '(leave empty to keep the current one)' : '' }}
                    </label>
                    <input type="password" name="password" class="{{ $field }}" autocomplete="new-password" {{ $employee->exists ? '' : 'required' }}>
                    <x-input-error :messages="$errors->get('password')" class="mt-1" />
                </div>

                {{-- Face photo: taken here by HR with the employee present. Check-in selfies are compared with it. --}}
                <div x-data="facePhoto()" class="space-y-2">
                    <label class="text-sm font-medium" for="face_photo">
                        Face photo {{ $employee->exists ? ($faceProfile ? '(registered - take a new one only to replace it)' : '(not registered yet)') : '' }}
                    </label>
                    <p class="text-xs text-gray-500">Employee faces the camera, face inside the oval, good light, no mask or sunglasses.</p>
                    <div class="relative w-40 aspect-[3/4] rounded-xl overflow-hidden bg-gray-900" x-show="on" x-cloak>
                        <video x-ref="video" class="absolute inset-0 w-full h-full object-cover -scale-x-100" playsinline muted></video>
                        <div class="absolute inset-[12%_15%] rounded-[50%] border-2 border-white/70" aria-hidden="true"></div>
                    </div>
                    <div class="relative w-40 aspect-[3/4] rounded-xl overflow-hidden" x-show="preview && !on" x-cloak>
                        <img :src="preview" alt="Face photo preview" class="absolute inset-0 w-full h-full object-cover -scale-x-100">
                    </div>
                    <button type="button" @click="on ? snap() : start()" class="px-3 py-2 bg-gray-800 text-white rounded-lg text-sm"
                        x-text="on ? 'Take photo' : (preview ? 'Retake photo' : 'Open camera')">Open camera</button>
                    <div class="text-sm text-amber-700" x-show="error" x-text="error"></div>
                    <div class="text-xs text-gray-500">No camera on this computer? Upload a front-facing photo instead:</div>
                    <input type="file" id="face_photo" name="face_photo" x-ref="file" accept="image/jpeg,image/png,image/webp" class="text-sm"
                        @change="picked($refs.file.files[0])" {{ $employee->exists ? '' : 'required' }}>
                    <div class="text-sm" x-show="status" x-text="status" :class="ok ? 'text-green-700' : 'text-red-700'"></div>
                    <x-input-error :messages="$errors->get('face_photo')" class="mt-1" />
                </div>

                @if ($employee->exists)
                    <div>
                        <label class="text-sm font-medium">Reason for change (saved in the audit log, required when changing status)</label>
                        <input name="reason" value="{{ old('reason') }}" class="{{ $field }}">
                        <x-input-error :messages="$errors->get('reason')" class="mt-1" />
                    </div>
                @endif

                <div class="flex justify-end gap-3">
                    <a href="{{ route('admin.employees.index') }}" class="px-4 py-2 text-gray-600">Cancel</a>
                    <button class="px-5 py-2 bg-indigo-600 text-white rounded-lg">Save</button>
                </div>
            </form>

            @if ($employee->exists)
                @include('admin.employees.partials.details')
            @endif
        </div>
    </div>
    <script>
        // Same camera, framing and oval as the attendance selfie, so the check-in comparison is like for like.
        function facePhoto() {
            return {
                on: false, preview: null, error: '', stream: null, status: '', ok: false,
                init() { window.FaceCamera.preloadFaceModels(); },
                async start() {
                    this.error = '';
                    try {
                        this.stream = await window.FaceCamera.startCamera(this.$refs.video);
                        this.on = true;
                    } catch (e) {
                        this.error = e.code === 'denied' ? 'Camera is blocked for this site. Allow it, or upload a photo below.' : 'No camera available. Upload a photo below.';
                    }
                },
                async snap() {
                    const file = await window.FaceCamera.grab(this.$refs.video, 'face.jpg');
                    window.FaceCamera.stopCamera(this.stream);
                    window.FaceCamera.setFiles(this.$refs.file, [file]);
                    this.on = false;
                    await this.picked(file);
                },
                // Makes the face code that check-in selfies are compared with. Saving still works without one:
                // the server then refuses the photo with the reason.
                async picked(file) {
                    this.preview = file ? URL.createObjectURL(file) : null;
                    if (!file) return;
                    this.status = 'Checking the face...'; this.ok = false;
                    const r = await window.FaceCamera.describeFace(file);
                    window.FaceCamera.setFaceFields(this.$el.closest('form'), r);
                    this.ok = r.count === 1;
                    this.status = this.ok ? 'Face found. You can save.' : (r.count > 1 ? 'More than one face. Retake with only the employee.' : 'No face found. Retake in better light, facing the camera.');
                },
            };
        }
    </script>
</x-app-layout>
