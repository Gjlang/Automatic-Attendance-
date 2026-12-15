<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">SOP videos</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')
    <div class="py-6">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin.leave-board._tabs')
            <x-flash />

            <section class="bg-white shadow rounded-xl p-4 space-y-3 text-sm">
                <h3 class="font-medium">Videos on the SOP page ({{ $videos->where('active', true)->count() }} shown)</h3>
                @forelse ($videos as $v)
                    <div class="border rounded-lg p-3 space-y-2" data-testid="sop-video-{{ $v->id }}">
                        <form method="POST" action="{{ route('admin.sop-videos.update', $v) }}" class="flex flex-wrap items-center gap-2">
                            @csrf @method('PUT')
                            <input name="title" value="{{ $v->title }}" maxlength="120" required class="flex-1 min-w-[12rem] {{ $field }}" aria-label="Title">
                            <label class="inline-flex items-center gap-1"><input type="checkbox" name="active" value="1" @checked($v->active)> Show</label>
                            <button class="px-3 py-1.5 rounded-lg border border-gray-300">Save</button>
                        </form>
                        <div class="flex flex-wrap items-center gap-2 text-gray-600">
                            <span>{{ $v->original_name }}, {{ $v->size ? round($v->size / 1048576, 1).' MB' : '' }}</span>
                            @if (! $v->fileExists())
                                <span class="text-red-700 font-medium">File missing on the server: not shown to staff. Replace it.</span>
                            @elseif ($v->check_note)
                                <span class="{{ $v->plays_on_iphone ? 'text-green-700' : 'text-amber-700' }}">{{ $v->check_note }}</span>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @unless ($loop->first)
                                <form method="POST" action="{{ route('admin.sop-videos.move', [$v, 'up']) }}">@csrf<button class="px-2 py-1 rounded border" aria-label="Move up">&uarr; Up</button></form>
                            @endunless
                            @unless ($loop->last)
                                <form method="POST" action="{{ route('admin.sop-videos.move', [$v, 'down']) }}">@csrf<button class="px-2 py-1 rounded border" aria-label="Move down">&darr; Down</button></form>
                            @endunless
                            @if ($v->fileExists())
                                <a href="{{ route('sop.video', $v) }}" target="_blank" rel="noopener" class="px-2 py-1 rounded border">Preview</a>
                            @endif
                            <label class="px-2 py-1 rounded border cursor-pointer">Replace...
                                <input type="file" accept="video/mp4,.mp4" class="sr-only" data-sop-file data-replace="{{ $v->id }}"></label>
                            <form method="POST" action="{{ route('admin.sop-videos.destroy', $v) }}" data-confirm="Delete &quot;{{ $v->title }}&quot; and its file?"
                                  data-reason-prompt="Reason for deleting this video (goes to the audit log):">
                                @csrf @method('DELETE')
                                <input type="hidden" name="reason" value="">
                                <button class="px-2 py-1 rounded border border-red-300 text-red-700">Delete</button>
                            </form>
                        </div>
                    </div>
                @empty
                    <p class="text-gray-500">No videos yet.</p>
                @endforelse
            </section>

            <section class="bg-white shadow rounded-xl p-4 space-y-3 text-sm">
                <h3 class="font-medium">Add a video</h3>
                <p class="text-gray-600">MP4 with H.264 video and AAC sound (iPhone: Settings &gt; Camera &gt; Formats &gt; <b>Most Compatible</b>, or export as H.264).
                    The file goes up in small pieces: a large video works even with the server's upload limit, and if the connection drops,
                    choose the same file again to carry on. Largest: {{ $maxMb }} MB.</p>
                <label class="block">Title (optional)
                    <input id="sop-title" maxlength="120" class="mt-1 w-full {{ $field }}"></label>
                <input type="file" accept="video/mp4,.mp4" data-sop-file class="block text-sm" aria-label="Choose an MP4 video">
                <div id="sop-upload" class="hidden space-y-1" data-init="{{ route('admin.sop-videos.upload') }}" data-chunk="{{ $chunkBytes }}"
                     data-base="{{ url('admin/sop-videos/upload') }}" role="status" aria-live="polite">
                    <progress max="100" value="0" class="w-full"></progress>
                    <p data-sop-msg></p>
                </div>
            </section>

            <section class="bg-white shadow rounded-xl p-4 space-y-3 text-sm">
                <h3 class="font-medium">Or pick a file copied to the server</h3>
                <p class="text-gray-600">In cPanel File Manager, upload the MP4 into <code>{{ $incomingPath }}</code>, then choose it here. It is checked and moved into place.</p>
                @if ($incoming->isEmpty())
                    <p class="text-gray-500">No MP4 files in that folder.</p>
                @else
                    <form method="POST" action="{{ route('admin.sop-videos.import') }}" class="flex flex-wrap items-center gap-2">
                        @csrf
                        <select name="file" class="{{ $field }}" aria-label="File">
                            @foreach ($incoming as $f)<option value="{{ $f['name'] }}">{{ $f['name'] }} ({{ round($f['size'] / 1048576, 1) }} MB)</option>@endforeach
                        </select>
                        <input name="title" placeholder="Title (optional)" maxlength="120" class="{{ $field }}" aria-label="Title">
                        <select name="replace" class="{{ $field }}" aria-label="Add or replace">
                            <option value="">Add as a new video</option>
                            @foreach ($videos as $v)<option value="{{ $v->id }}">Replace: {{ $v->title }}</option>@endforeach
                        </select>
                        <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Use this file</button>
                    </form>
                @endif
            </section>

            <details class="bg-white shadow rounded-xl p-4 text-sm">
                <summary class="cursor-pointer font-medium">Server limits</summary>
                <dl class="mt-2 grid grid-cols-[12rem_1fr] gap-1">
                    @foreach ($limits as $k => $v)<dt class="text-gray-500">{{ $k }}</dt><dd>{{ $v }}</dd>@endforeach
                </dl>
                <p class="mt-2 text-gray-600">Browser uploads send {{ round($chunkBytes / 1024) }} KB per request, so only post_max_size above that matters.</p>
            </details>
        </div>
    </div>
</x-app-layout>
