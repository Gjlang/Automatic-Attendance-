<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">SOP videos</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 space-y-4">
            <section role="alert" class="bg-red-50 border-4 border-red-600 rounded-2xl p-5 sm:p-6 space-y-4 text-red-900" data-testid="sop-fines">
                <h3 class="text-2xl sm:text-3xl font-extrabold uppercase">&#9888; Warning: RM10 fine</h3>
                <ol class="list-decimal ps-6 space-y-4 text-lg sm:text-xl font-semibold">
                    <li>Not feeling well? <u>Call your HOD first.</u> The HOD approves and tells the group.
                        <span class="block text-red-700">Only posting your proof in the team group, without calling the HOD: <b>RM10 fine</b>.</span></li>
                    <li>Leave form not submitted: <b>RM10 fine</b>.</li>
                    <li>Image (photo / proof) not sent: <b>RM10 fine</b>.</li>
                </ol>
            </section>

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
