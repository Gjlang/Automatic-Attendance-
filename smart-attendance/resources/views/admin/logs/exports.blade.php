<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">My exports</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4"
            x-data x-init="if (document.querySelector('[data-preparing]')) setTimeout(() => location.reload(), 5000)">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm" role="status">{{ session('status') }}</div>
            @endif

            <div class="bg-white shadow rounded-xl divide-y text-sm">
                @forelse ($exports as $e)
                    <div class="p-4 flex flex-wrap items-center gap-3">
                        <span class="font-medium">#{{ $e->id }} {{ $e->kind === 'report' ? 'Report' : 'Logs' }}: {{ implode(', ', $e->log_types) }}</span>
                        <span class="text-gray-500">{{ strtoupper($e->format) }} &middot; {{ $e->created_at->format('d M H:i') }}</span>
                        <span class="ml-auto">
                            @if (in_array($e->status, ['queued', 'processing'], true))
                                <span data-preparing class="text-amber-700">Preparing...</span>
                            @elseif ($e->isDownloadable())
                                <span class="text-green-700">Ready ({{ $e->row_count }} rows)</span>
                                <a href="{{ route('admin.exports.download', $e) }}" class="ml-2 px-3 py-1.5 rounded-lg bg-indigo-600 text-white">Download</a>
                                <span class="text-xs text-gray-500">until {{ $e->expires_at->format('d M H:i') }}</span>
                            @elseif ($e->status === 'failed')
                                <span class="text-red-700" title="{{ $e->error }}">Failed</span>
                            @else
                                <span class="text-gray-500">Expired</span>
                            @endif
                        </span>
                    </div>
                @empty
                    <div class="p-6 text-center text-gray-500">No exports yet.</div>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
