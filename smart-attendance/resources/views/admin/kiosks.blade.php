<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Kiosks</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')
    {{-- R27 Admin > Kiosks (HR Admin and Super Admin). Every change asks for a reason and goes to the audit log. --}}
    <div class="py-6">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
            <x-flash />

            @if ($fakeLiveness)
                <div class="rounded-xl bg-red-50 border border-red-200 text-red-900 p-4 text-sm" data-testid="fake-liveness-warning">
                    <strong>No real liveness check on this server</strong> (liveness driver "fake"). A kiosk cannot tell a live
                    person from a photo or video held up to the camera. Keep "Kiosk scans verify automatically" OFF and check
                    the kiosk photos in Review every day.
                </div>
            @endif

            <div class="bg-white shadow rounded-xl p-5 text-sm space-y-2">
                <p>A kiosk is a shared tablet or laptop at the office. Employees look at the camera, the system recognises the
                    face, they tap "Yes" and the check-in or check-out is saved on <strong>their own</strong> record (My attendance,
                    dashboard, Excel, payroll), exactly like a scan from their phone.</p>
                <p class="text-gray-600"><strong>GPS and the office QR code are not used at a kiosk:</strong> the paired device
                    itself (and its IP list, if you set one) shows the scan was made at the office. Anyone who takes the device
                    away could still use it, unless the IP list is set, so revoke a lost device at once.</p>
                <p class="text-gray-600">Recognition: the best face must score at least {{ \App\Models\Setting::get('kiosk_match_threshold') }}
                    and be {{ \App\Models\Setting::get('kiosk_match_margin') }} ahead of the next most similar person, otherwise the
                    kiosk says "We couldn't recognise you".</p>
            </div>

            <section class="bg-white shadow rounded-xl p-5 text-sm space-y-3">
                <h3 class="font-semibold text-base">Kiosk scans verify automatically:
                    <span class="{{ $autoVerify ? 'text-green-700' : 'text-amber-700' }}" data-testid="auto-verify-state">{{ $autoVerify ? 'ON' : 'OFF (pilot)' }}</span></h3>
                <p class="text-gray-600">OFF (pilot): every kiosk scan is saved with its real time but waits for HR in the Review queue
                    (badge "Kiosk"). A waiting day is never counted as unpaid leave. ON: scans that pass are verified at once.</p>
                @if (auth()->user()->hasRole('Super Admin'))
                    <form method="POST" action="{{ route('admin.kiosks.auto-verify') }}" class="flex flex-wrap gap-2">
                        @csrf
                        <input type="hidden" name="enabled" value="{{ $autoVerify ? 0 : 1 }}">
                        <input name="reason" required minlength="3" maxlength="500" placeholder="Reason (saved in the audit log)" class="{{ $field }} flex-1 min-w-48" aria-label="Reason">
                        <button class="px-4 py-2 rounded-lg text-white {{ $autoVerify ? 'bg-amber-600' : 'bg-green-600' }}"
                            data-confirm="{{ $autoVerify ? 'Switch back to pilot mode (every kiosk scan waits for HR)?' : 'Verify kiosk scans automatically?' }}">
                            {{ $autoVerify ? 'Switch OFF (pilot)' : 'Switch ON' }}</button>
                    </form>
                @endif
            </section>

            <section class="bg-white shadow rounded-xl p-5 text-sm space-y-3" data-testid="pair-kiosk">
                <h3 class="font-semibold text-base">Make this device a kiosk</h3>
                <p class="text-gray-600">Do this on the tablet itself, signed in as yourself. After saving you are signed out and the
                    device opens the kiosk page. This device's IP address as the server sees it: <strong>{{ $myIp }}</strong>.</p>
                <form method="POST" action="{{ route('admin.kiosks.pair') }}" class="grid sm:grid-cols-3 gap-2">
                    @csrf
                    <input name="name" required minlength="2" maxlength="60" value="{{ old('name') }}" placeholder="Name, e.g. Front door" class="{{ $field }}" aria-label="Kiosk name">
                    <input name="allowed_ips" value="{{ old('allowed_ips') }}" placeholder="Allowed IPs (optional, comma-separated)" class="{{ $field }}" aria-label="Allowed IP addresses">
                    <input name="reason" required minlength="3" maxlength="500" value="{{ old('reason') }}" placeholder="Reason (saved in the audit log)" class="{{ $field }}" aria-label="Reason">
                    <div class="sm:col-span-3">
                        <button class="px-4 py-2 rounded-lg bg-indigo-600 text-white" data-confirm="Make THIS device a kiosk? You will be signed out on this device.">Make this device a kiosk</button>
                    </div>
                </form>
                @if ($errors->any())
                    <ul class="text-red-700 list-disc ms-5">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                @endif
            </section>

            <section class="bg-white shadow rounded-xl divide-y text-sm" data-testid="kiosk-list">
                <h3 class="font-semibold text-base p-5">Kiosk devices</h3>
                @forelse ($kiosks as $k)
                    <div class="p-5 space-y-2">
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="font-semibold text-base">{{ $k->name }}</span>
                            @if ($k->revoked_at)
                                <span class="badge bg-gray-200 text-gray-700">Revoked {{ $k->revoked_at->uiDateTime() }}</span>
                            @else
                                <span class="badge bg-green-100 text-green-800">Active</span>
                            @endif
                            <span class="text-gray-500">Last seen: {{ $k->last_seen_at?->uiDateTime() ?? 'never' }}</span>
                            <span class="text-gray-500">Paired by {{ $k->pairedBy?->label() ?? '-' }} on {{ $k->created_at?->uiDate() }}</span>
                            <span class="text-gray-500">IPs: {{ $k->allowed_ips ?: 'any' }}</span>
                        </div>
                        @unless ($k->revoked_at)
                            <details>
                                <summary class="cursor-pointer text-indigo-700">Rename / IP list / revoke</summary>
                                <form method="POST" action="{{ route('admin.kiosks.update', $k) }}" class="grid sm:grid-cols-4 gap-2 mt-2">
                                    @csrf @method('PUT')
                                    <input name="name" required minlength="2" maxlength="60" value="{{ $k->name }}" class="{{ $field }}" aria-label="Kiosk name">
                                    <input name="allowed_ips" value="{{ $k->allowed_ips }}" placeholder="Allowed IPs (empty = any)" class="{{ $field }}" aria-label="Allowed IP addresses">
                                    <input name="reason" required minlength="3" maxlength="500" placeholder="Reason" class="{{ $field }}" aria-label="Reason">
                                    <button class="px-4 py-2 rounded-lg bg-gray-800 text-white">Save</button>
                                </form>
                                <form method="POST" action="{{ route('admin.kiosks.revoke', $k) }}" class="flex flex-wrap gap-2 mt-2"
                                      data-confirm="Revoke {{ $k->name }}? That device stops working at once and must be paired again.">
                                    @csrf
                                    <input name="reason" required minlength="3" maxlength="500" placeholder="Reason to revoke (e.g. device lost)" class="{{ $field }} flex-1" aria-label="Reason to revoke">
                                    <button class="px-4 py-2 rounded-lg bg-red-700 text-white">Revoke</button>
                                </form>
                            </details>
                        @endunless
                    </div>
                @empty
                    <p class="p-5 text-gray-500">No kiosk yet.</p>
                @endforelse
            </section>

            <section class="bg-white shadow rounded-xl text-sm overflow-x-auto" data-testid="kiosk-activity">
                <h3 class="font-semibold text-base p-5 pb-2">Recent kiosk scans</h3>
                <table class="min-w-full">
                    <thead class="text-left text-gray-500"><tr>
                        <th class="px-5 py-2">Time</th><th class="px-3 py-2">Kiosk</th><th class="px-3 py-2">Employee</th>
                        <th class="px-3 py-2">Type</th><th class="px-3 py-2">Result</th></tr></thead>
                    <tbody class="divide-y">
                        @forelse ($activity as $a)
                            <tr>
                                <td class="px-5 py-2 whitespace-nowrap">{{ $a->server_time?->uiDateTime() }}</td>
                                <td class="px-3 py-2">{{ $a->kiosk?->name }}</td>
                                <td class="px-3 py-2">{{ $a->user?->label() }}</td>
                                <td class="px-3 py-2">{{ $a->type === 'in' ? 'Check-in' : 'Check-out' }}</td>
                                <td class="px-3 py-2">{{ \App\Support\Status::label($a->final_result) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-4 text-gray-500">No kiosk scans yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
        </div>
    </div>
</x-app-layout>
