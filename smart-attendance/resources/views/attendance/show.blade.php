<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Attendance</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-md mx-auto px-4">
            @if (session('attendance_flash'))
                @php($flash = session('attendance_flash'))
                <div class="mb-4 rounded-xl p-4 text-sm
                    {{ $flash['kind'] === 'success' ? 'bg-green-100 text-green-800' : '' }}
                    {{ $flash['kind'] === 'error' ? 'bg-red-100 text-red-800' : '' }}
                    {{ in_array($flash['kind'], ['info', 'confirm']) ? 'bg-amber-100 text-amber-800' : '' }}">
                    {{ $flash['message'] }}
                </div>
            @endif

            <div class="bg-white shadow rounded-2xl p-6 text-center space-y-4">
                <div class="text-sm text-gray-500">{{ now()->format('l, d M Y') }}</div>
                <div id="clock" class="text-5xl font-semibold tracking-tight">{{ now()->format('H:i') }}</div>
                <div class="text-gray-700">{{ auth()->user()->name }}</div>

                @if ($state['mode'] === 'checkin')
                    <div class="text-gray-500 text-sm">Not checked in yet today.</div>
                @elseif ($state['mode'] === 'checkout')
                    <div class="text-gray-500 text-sm">
                        Checked in at <strong>{{ $state['day']->opened_at->format('H:i') }}</strong>
                        @if ($state['day']->expected_end_at)
                            &middot; work ends {{ $state['day']->expected_end_at->format('H:i') }}
                        @endif
                    </div>
                @else
                    <div class="text-gray-500 text-sm">
                        In {{ $state['day']->opened_at->format('H:i') }} &middot; Out {{ $state['day']->closed_at->format('H:i') }}
                        ({{ intdiv((int) $state['day']->total_minutes, 60) }}h {{ ((int) $state['day']->total_minutes) % 60 }}m)
                    </div>
                @endif

                @if ($state['mode'] !== 'done' || $state['can_update'])
                    <form method="POST" action="{{ route('attendance.store') }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="nonce" value="{{ $nonce }}">
                        <input type="hidden" name="device_time" id="device_time">

                        @if ($state['mode'] === 'done')
                            <input type="hidden" name="action" value="update">
                        @endif

                        @if ($state['mode'] === 'checkout' && $state['needs_confirm'])
                            <label class="flex items-center justify-center gap-2 text-sm text-gray-700">
                                <input type="checkbox" name="confirm" value="1" class="rounded border-gray-300">
                                Yes, I am leaving now
                            </label>
                        @endif

                        <button type="submit"
                            class="w-full py-4 rounded-xl text-white text-lg font-semibold
                            {{ $state['mode'] === 'checkin' ? 'bg-indigo-600 hover:bg-indigo-700' : 'bg-emerald-600 hover:bg-emerald-700' }}">
                            @if ($state['mode'] === 'checkin') Check in
                            @elseif ($state['mode'] === 'checkout') Check out
                            @else Update check-out time
                            @endif
                        </button>
                    </form>
                @else
                    <div class="text-sm text-gray-500">You are done for today. See you tomorrow.</div>
                @endif

                <p class="text-xs text-gray-400">
                    Location and face verification will be switched on in the next phases.
                </p>
            </div>
        </div>
    </div>

    <script>
        (function () {
            const clock = document.getElementById('clock');
            const dt = document.getElementById('device_time');
            function tick() {
                const d = new Date();
                if (clock) clock.textContent = d.toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', hour12: false});
                if (dt) dt.value = d.toISOString();
            }
            tick();
            setInterval(tick, 15000);
        })();
    </script>
</x-app-layout>
