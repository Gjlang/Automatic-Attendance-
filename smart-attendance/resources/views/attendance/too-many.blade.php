<x-app-layout>
    <div class="py-10">
        <div class="max-w-md mx-auto px-4">
            <div class="bg-white shadow rounded-2xl p-6 text-center space-y-4">
                <div class="text-4xl" aria-hidden="true">&#9203;</div>
                <h1 class="text-xl font-semibold">Too many tries</h1>
                <p class="text-gray-600">
                    Please wait about {{ (int) ceil($seconds / 60) }} minute(s), then open the attendance page again.
                    Your earlier scans are already saved.
                </p>
                <p class="text-gray-500 text-sm">Sila tunggu sebentar, kemudian buka semula halaman kehadiran.</p>
                <a href="{{ route('attendance.show') }}" class="block w-full py-3 rounded-xl bg-indigo-600 text-white">Back to attendance</a>
            </div>
        </div>
    </div>
</x-app-layout>
