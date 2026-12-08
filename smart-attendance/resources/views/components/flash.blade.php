{{-- Flash / toast messages: success dismissible, errors stay until fixed. --}}
@if (session('status'))
    <div x-data="{ open: true }" x-show="open" class="flex items-start gap-3 rounded-xl bg-green-50 ring-1 ring-green-600/30 p-3 text-sm text-green-900" role="status">
        <svg class="h-5 w-5 shrink-0 text-green-700" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-8 8a1 1 0 01-1.4 0l-4-4a1 1 0 111.4-1.4L8 12.6l7.3-7.3a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
        <p class="flex-1">{{ session('status') }}</p>
        <button type="button" @click="open = false" class="-m-1 p-1 rounded-lg text-green-800 hover:bg-green-100" aria-label="Dismiss message">✕</button>
    </div>
@endif
@if ($errors->any())
    <div class="rounded-xl bg-red-50 ring-1 ring-red-600/30 p-3 text-sm text-red-900" role="alert">
        @foreach ($errors->all() as $error)
            <p>{{ $error }}</p>
        @endforeach
    </div>
@endif
