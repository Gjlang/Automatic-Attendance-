<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Notifications</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="bg-white shadow rounded-2xl divide-y text-sm">
                @forelse ($items as $item)
                    <div class="px-4 py-3 flex gap-3 {{ $item['unread'] ? 'bg-indigo-50' : '' }}">
                        <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full {{ $item['unread'] ? 'bg-indigo-600' : 'bg-transparent' }}" aria-hidden="true"></span>
                        <div class="flex-1 space-y-1">
                            <div class="{{ $item['unread'] ? 'font-medium text-gray-900' : 'text-gray-700' }}">
                                @if ($item['unread']) <span class="sr-only">New:</span> @endif
                                {{ $item['text'] }}
                            </div>
                            <div class="flex gap-3 text-xs text-gray-500">
                                <span>{{ $item['at']->uiDateTime() }}</span>
                                @if ($item['url']) <a href="{{ $item['url'] }}" class="text-indigo-600">Open</a> @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="px-4 py-6 text-center text-gray-500">No notifications yet.</div>
                @endforelse
            </div>
        </div>
    </div>
</x-app-layout>
