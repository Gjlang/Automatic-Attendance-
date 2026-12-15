<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">SOP videos</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 space-y-4">
            <div class="bg-white shadow rounded-2xl p-4 text-sm">
                @forelse ($videos as $video)
                    {{-- A video downloads only when played. --}}
                    <figure class="space-y-1 @if (! $loop->first) mt-6 @endif">
                        <video controls playsinline preload="none" class="w-full rounded-lg bg-black aspect-video"
                               src="{{ route('sop.video', $video) }}" aria-label="{{ $video->title }}"></video>
                        <figcaption class="text-gray-700 font-medium">{{ $video->title }}</figcaption>
                    </figure>
                @empty
                    <p class="text-center text-gray-500 py-6">No SOP videos yet.</p>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
