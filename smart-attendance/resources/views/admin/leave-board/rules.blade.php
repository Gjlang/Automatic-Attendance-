<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Leave rules</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')
    <div class="py-6">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin.leave-board._tabs')
            <x-flash />

            <form method="GET" class="flex items-center gap-2 text-sm px-4 sm:px-0">
                <label for="year" class="text-gray-700">Year</label>
                <input id="year" type="number" name="year" value="{{ $year }}" min="2000" max="2100" class="w-24 {{ $field }}" data-autosubmit>
            </form>

            <form method="POST" action="{{ route('admin.leave-board.unpaid-from') }}" class="bg-white shadow rounded-xl p-4 space-y-3 text-sm"
                  data-reason-prompt="Reason for changing when unpaid leave starts (goes to the audit log):" data-testid="unpaid-from">
                @csrf
                <input type="hidden" name="reason" value="">
                <h3 class="font-medium">{{ \App\Support\UnpaidLeave::LABEL }}</h3>
                <label class="block">Counts from
                    <input type="date" name="unpaid_from" value="{{ $unpaidFrom }}" class="mt-1 block {{ $field }}">
                    <span class="text-xs text-gray-500">A working day with no check-in counts as unpaid only from this date (and never before a
                        person's join date). Days before it show as "Not checked in" and are not counted. Empty = from each person's start date.</span></label>
                <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Save</button>
            </form>

            @foreach ([$year => $rules, $year + 1 => $nextRules] as $y => $r)
                <form method="POST" action="{{ route('admin.leave-board.rules.save') }}" class="bg-white shadow rounded-xl p-4 space-y-3 text-sm"
                      data-reason-prompt="Reason for changing the {{ $y }} rules (goes to the audit log):">
                    @csrf
                    <input type="hidden" name="year" value="{{ $y }}">
                    <input type="hidden" name="reason" value="">
                    <h3 class="font-medium">Rules for {{ $y }}</h3>
                    <div class="grid sm:grid-cols-3 gap-3">
                        <label class="block">Default annual leave (days)
                            <input type="number" name="default_days" min="0" max="365" value="{{ $r['default_days'] }}" class="mt-1 w-full {{ $field }}">
                            <span class="text-xs text-gray-500">For people with no figure of their own on the board.</span></label>
                        <label class="block">Most days carried into {{ $y }}
                            <input type="number" name="carry_max" min="0" max="365" value="{{ $r['carry_max'] }}" class="mt-1 w-full {{ $field }}">
                            <span class="text-xs text-gray-500">Empty = no limit.</span></label>
                        <label class="block">Carried days expire on
                            <input type="date" name="carry_expires" value="{{ $r['carry_expires'] }}" class="mt-1 w-full {{ $field }}">
                            <span class="text-xs text-gray-500">Empty = they never expire. Carried days are used first.</span></label>
                    </div>
                    @if ($r['carry_applied_at'])
                        <p class="text-gray-600">Carry-forward into {{ $y }} was applied {{ $r['carry_applied_at'] }} by {{ $r['carry_applied_by'] }}.</p>
                    @endif
                    <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Save {{ $y }} rules</button>
                </form>
            @endforeach

            <section class="bg-white shadow rounded-xl p-4 space-y-3 text-sm" data-testid="carry-forward">
                <h3 class="font-medium">Start next year: carry {{ $year }} into {{ $year + 1 }}</h3>
                <p class="text-gray-600">Nothing happens automatically. Look at the preview, change any figure, then apply. Applying again sets the same
                    figures (it never adds twice). Each change is in the audit log.</p>
                @if ($preview === null)
                    <a href="{{ route('admin.leave-board.rules', ['year' => $year, 'preview' => 1]) }}" class="inline-block px-4 py-2 rounded-lg border border-gray-300">Show the preview</a>
                @elseif ($preview->isEmpty())
                    <p>No eligible employees with an entitlement in {{ $year }}.</p>
                @else
                    <form method="POST" action="{{ route('admin.leave-board.carry') }}" data-confirm="Set the carried-forward days for {{ $year + 1 }} as shown?"
                          data-reason-prompt="Reason (goes to the audit log):">
                        @csrf
                        <input type="hidden" name="year" value="{{ $year }}">
                        <input type="hidden" name="reason" value="">
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="text-left text-gray-600"><tr>
                                    <th class="py-1 pe-3">Employee</th><th class="py-1 pe-3">Unused at end of {{ $year }}</th>
                                    <th class="py-1 pe-3">Now set for {{ $year + 1 }}</th><th class="py-1">Carry into {{ $year + 1 }}</th>
                                </tr></thead>
                                <tbody>
                                    @foreach ($preview as $p)
                                        <tr class="border-t">
                                            <td class="py-1 pe-3">{{ $p['user']->name }}</td>
                                            <td class="py-1 pe-3 {{ $p['unused'] < 0 ? 'text-red-700' : '' }}">{{ $p['unused'] }}</td>
                                            <td class="py-1 pe-3">{{ $p['current'] ?? '-' }}</td>
                                            <td class="py-1"><input type="number" min="0" max="365" name="carry[{{ $p['user']->id }}]" value="{{ $p['carry'] }}"
                                                class="w-20 {{ $field }}" aria-label="Carry for {{ $p['user']->name }}"></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="text-gray-600 mt-2">Capped at {{ $nextRules['carry_max'] ?? 'no limit' }} (the {{ $year + 1 }} rule). Negative balances carry 0.</p>
                        <button class="mt-2 px-4 py-2 bg-indigo-600 text-white rounded-lg">Apply carry-forward</button>
                    </form>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
