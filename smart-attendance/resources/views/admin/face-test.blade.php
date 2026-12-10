<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Face service test</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 space-y-4">
            <div class="rounded-xl p-4 text-sm {{ $health['ok'] ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800' }}">
                Driver <strong>{{ config('attendance.face.driver') }}</strong>: {{ $health['message'] }}
                @if ($health['model_version']) (model {{ $health['model_version'] }}) @endif
            </div>

            <form method="POST" action="{{ route('admin.face-test.run') }}" enctype="multipart/form-data" class="bg-white shadow rounded-xl p-4 space-y-3 text-sm">
                @csrf
                <p>Upload a picture to see what the face service detects. The picture is not stored. The face template is never shown.</p>
                <input type="file" name="image" accept="image/*" required class="block w-full" aria-label="Test image">
                <x-input-error :messages="$errors->get('image')" />
                <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Test</button>
            </form>

            @if ($result)
                <div class="bg-white shadow rounded-xl p-4 text-sm space-y-1">
                    @isset($result['error'])
                        <div class="text-red-700">{{ $result['error'] }}</div>
                    @else
                        <div>Faces found: <strong>{{ $result['face_count'] }}</strong></div>
                        <div>Quality: <strong>{{ $result['quality'] }}</strong> (minimum in settings: {{ \App\Models\Setting::get('face_min_quality') }})</div>
                        <div>Model: {{ $result['model_version'] }}</div>
                        <div>Template size: {{ $result['embedding_length'] }} numbers (values hidden)</div>
                    @endisset
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
