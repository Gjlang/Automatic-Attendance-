<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Office QR code</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-md mx-auto px-4 space-y-4">
            <div class="bg-white shadow rounded-2xl p-8 text-center" id="printable">
                <div class="text-xl font-semibold mb-1">{{ config('app.name') }}</div>
                <div class="text-gray-500 mb-4 text-sm">Scan when you arrive and when you leave</div>
                <div class="inline-block">{!! $svg !!}</div>
                <div class="text-xs text-gray-400 mt-4 break-all">{{ $url }}</div>
            </div>
            <a href="{{ route('admin.qr.print') }}" class="block text-center w-full py-3 bg-indigo-600 text-white rounded-xl print:hidden">Open A4 print version</a>
            <p class="text-xs text-gray-500 print:hidden">
                This QR is permanent. It only opens the attendance page, and the employee must still be logged in,
                registered and (from Phase 3) physically at the office. Make sure APP_URL in .env is the public HTTPS address before printing.
            </p>
        </div>
    </div>
</x-app-layout>
