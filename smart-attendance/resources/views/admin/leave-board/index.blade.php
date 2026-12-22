<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Leave roster {{ $year }}</h2>
    </x-slot>

    @php($field = 'rounded border-gray-300 text-xs px-1 py-0.5')
    {{-- Read-only by default: a tidy sheet. "Edit roster" (?edit=1) shows the boxes. --}}
    @php($editing = request()->boolean('edit'))
    <div class="py-6">
        <div class="max-w-[100rem] mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin.leave-board._tabs')
            <x-flash />

            <form method="GET" class="flex flex-wrap items-center gap-2 text-sm px-4 sm:px-0">
                <label for="year" class="text-gray-700">Year</label>
                <input id="year" type="number" name="year" value="{{ $year }}" min="2000" max="2100" class="w-24 rounded-lg border-gray-300 text-sm" data-autosubmit>
                <input type="search" name="q" value="{{ $q }}" placeholder="Search name or ID" class="rounded-lg border-gray-300 text-sm" aria-label="Search">
                <button class="px-3 py-2 rounded-lg border border-gray-300 bg-white">Search</button>
                <a href="{{ route('admin.leave-board.rules', ['year' => $year, 'preview' => 1]) }}" class="px-3 py-2 rounded-lg border border-gray-300 bg-white">Start next year...</a>
                <a href="{{ route('admin.leave-board.year', ['year' => $year, 'print' => 1]) }}" class="px-3 py-2 rounded-lg border border-gray-300 bg-white" data-testid="roster-print">Print</a>
                <a href="{{ route('admin.leave-board.export', ['year' => $year]) }}" class="px-3 py-2 rounded-lg bg-green-700 text-white" data-testid="roster-excel">Excel</a>
                @if ($editing)
                    <a href="{{ route('admin.leave-board.index', ['year' => $year, 'q' => $q ?: null]) }}" class="ms-auto px-4 py-2 rounded-lg border border-gray-300 bg-white" data-testid="roster-done">Done editing</a>
                @else
                    <a href="{{ route('admin.leave-board.index', ['year' => $year, 'q' => $q ?: null, 'edit' => 1]) }}" class="ms-auto px-4 py-2 rounded-lg bg-indigo-600 text-white" data-testid="roster-edit">Edit roster</a>
                @endif
                @if ($editing)<input type="hidden" name="edit" value="1">@endif
            </form>

            @if ($editing)
            <div class="bg-indigo-50 border border-indigo-200 rounded-xl p-4 text-sm text-gray-700 space-y-1" data-testid="roster-edit-help">
                <p>Change the white boxes, then <b>Save changes</b>: you are asked to confirm and to give a reason, and every change goes to the audit log.
                    Untick <b>Eligible</b> for someone who does not take annual leave: the leave form then refuses annual leave for them.</p>
                <p><b>Month boxes</b> are the real leave records (past months and years too): type e.g. <b>15 - AL</b>, or <b>16, 19 &amp; 20 - MC</b>,
                    several types separated by <b>;</b>. Saving creates approved leave, and removing a day cancels it (Leave records, balances,
                    Excel and attendance follow). Codes: {{ implode(', ', array_keys(\App\Services\LeaveBoardService::typesByCode())) }}.
                    Red <b>UL</b> under a box = unpaid days from attendance (no check-in / check-out): fix those with a correction.
                    Pending requests are not in the boxes: decide them on Leave records.</p>
                @if ($q === '')
                    <p>Use <b>&uarr; &darr;</b> next to a name to move the row inside its company, then Save changes. Print and Excel use the same order.</p>
                @endif
            </div>

            @endif
            <details class="bg-white shadow rounded-xl px-4 py-2 text-sm text-gray-700">
                <summary class="cursor-pointer font-medium">What the columns mean</summary>
                <p class="mt-2"><b>B/F</b> = days carried forward from {{ $year - 1 }} (used first). <b>AL</b> = this year's entitlement. <b>ENT BTD</b> = earned to date.
                    <b>ALT</b> annual leave taken, <b>MCT</b> medical leave taken, <b>Pending</b> annual leave waiting for approval,
                    <b>BAL</b> = B/F + AL - ALT. <b>UNPAID</b> = {{ \App\Support\UnpaidLeave::LABEL }} days so far + unpaid leave applied for or approved (UL, UL/MC, UL/EL). Working days only.</p>
            </details>

            <form method="POST" action="{{ route('admin.leave-board.save') }}" data-roster data-confirm="Save the changes to the leave roster for {{ $year }}?"
                  data-reason-prompt="Reason for this change (goes to the audit log):">
                @csrf
                <input type="hidden" name="year" value="{{ $year }}">
                <input type="hidden" name="reason" value="">
                <div class="bg-white shadow rounded-xl overflow-x-auto">
                    <table class="{{ $editing ? 'min-w-[1500px]' : 'min-w-[1100px]' }} w-full text-xs border-collapse" data-testid="leave-board">
                        <thead class="bg-gray-100 text-gray-700">
                            <tr>
                                <th class="border px-1 py-1">No</th>
                                <th class="border px-1 py-1 text-left">NAME</th>
                                @foreach (\App\Services\LeaveBoardService::MONTHS as $m)<th class="border px-1 py-1">{{ $m }}</th>@endforeach
                                <th class="border px-1 py-1">{{ $year - 1 }} B/F</th>
                                <th class="border px-1 py-1">{{ $year }} AL</th>
                                <th class="border px-1 py-1">ENT BTD</th>
                                <th class="border px-1 py-1">ALT</th>
                                <th class="border px-1 py-1">MCT</th>
                                <th class="border px-1 py-1">Pending</th>
                                <th class="border px-1 py-1">BAL</th>
                                <th class="border px-1 py-1">UNPAID</th>
                                <th class="border px-1 py-1">Eligible</th>
                                <th class="border px-1 py-1 text-left">Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            @php($n = 0)
                            @forelse ($rows->groupBy(fn ($r) => $r['group'] ?: 'OTHERS') as $group => $groupRows)
                                <tr class="bg-gray-50" data-roster-group><td class="border"></td><td class="border px-1 py-1 font-bold underline" colspan="22">{{ $group }}</td></tr>
                                @foreach ($groupRows as $r)
                                    @php($id = $r['user']->id)
                                    <tr class="align-top" data-testid="board-row-{{ $id }}" data-roster-row>
                                        <td class="border px-1 text-center" data-roster-no>{{ ++$n }}</td>
                                        <td class="border px-1 py-1 min-w-[12rem]">
                                            <div class="flex items-start justify-between gap-1">
                                                <span class="font-semibold">{{ $r['user']->label() }}</span>
                                                @if ($editing && $q === '')
                                                    <span class="whitespace-nowrap">
                                                        <input type="hidden" name="rows[{{ $id }}][order]" value="{{ $loop->iteration }}" data-roster-order>
                                                        <button type="button" data-move="up" class="px-1 border rounded" aria-label="Move {{ $r['user']->name }} up">&uarr;</button>
                                                        <button type="button" data-move="down" class="px-1 border rounded" aria-label="Move {{ $r['user']->name }} down">&darr;</button>
                                                    </span>
                                                @endif
                                            </div>
                                            @if ($editing)
                                            <label class="block text-gray-500">Join date
                                                <input type="date" name="rows[{{ $id }}][join_date]" value="{{ $r['user']->join_date?->toDateString() }}" class="{{ $field }}"></label>
                                            <select name="rows[{{ $id }}][company]" class="{{ $field }} mt-0.5 w-full" aria-label="Company of {{ $r['user']->name }}">
                                                <option value="">Company...</option>
                                                @foreach ($companies as $c)
                                                    <option value="{{ $c }}" @selected($r['user']->company === $c)>{{ $c }}</option>
                                                @endforeach
                                            </select>
                                            @else
                                                <div class="text-gray-500">{{ collect([$r['user']->company, $r['user']->join_date ? 'Joined '.$r['user']->join_date->format('d M Y') : null])->filter()->implode(' · ') }}</div>
                                            @endif
                                        </td>
                                        @for ($m = 1; $m <= 12; $m++)
                                            <td class="border px-1 {{ $editing ? '' : 'py-1 min-w-[5.5rem]' }}">
                                                @if (! $editing)
                                                    @foreach (array_filter(explode('; ', $r['edit'][$m])) as $line)<div class="whitespace-nowrap">{{ $line }}</div>@endforeach
                                                @else
                                                {{-- Only changed boxes are sent (app.js), so a big roster stays under the server's input limit. --}}
                                                <textarea name="cells[{{ $id }}][{{ $m }}]" rows="2" data-orig="{{ $r['edit'][$m] }}" class="{{ $field }} w-24 resize-y"
                                                    aria-label="{{ \App\Services\LeaveBoardService::MONTHS[$m - 1] }} leave of {{ $r['user']->name }}">{{ old("cells.$id.$m", $r['edit'][$m]) }}</textarea>
                                                @endif
                                                @if ($r['auto'][$m])<div class="text-red-700 font-semibold whitespace-nowrap" title="Unpaid days from attendance">{{ $r['auto'][$m] }}</div>@endif
                                            </td>
                                        @endfor
                                        <td class="border px-1 text-center">@if ($editing)<input type="number" min="0" max="365" name="rows[{{ $id }}][carried_forward_days]" value="{{ $r['carried'] }}" class="{{ $field }} w-14" aria-label="B/F of {{ $r['user']->name }}">@else{{ $r['carried'] }}@endif</td>
                                        <td class="border px-1 text-center">@if ($editing)<input type="number" min="0" max="365" name="rows[{{ $id }}][entitled_days]" value="{{ $r['entitled'] }}" class="{{ $field }} w-14" aria-label="AL of {{ $r['user']->name }}">@else{{ $r['entitled'] }}@endif</td>
                                        <td class="border px-1 text-center">{{ $r['ent_btd'] ?? '-' }}</td>
                                        <td class="border px-1 text-center">{{ $r['alt'] }}</td>
                                        <td class="border px-1 text-center">{{ $r['mct'] }}</td>
                                        <td class="border px-1 text-center">{{ $r['pending'] ?: '' }}</td>
                                        <td class="border px-1 text-center font-semibold {{ $r['balance'] !== null && $r['balance'] < 0 ? 'text-red-700' : '' }}">{{ $r['eligible'] ? ($r['balance'] ?? '-') : 'NO ENTITLEMENT' }}</td>
                                        <td class="border px-1 text-center {{ $r['unpaid'] ? 'text-red-700 font-semibold' : '' }}" title="{{ implode(', ', $r['unpaid_dates']) }}">{{ $r['unpaid'] ?: '' }}</td>
                                        <td class="border px-1 text-center">
                                            @if ($editing)
                                                <input type="hidden" name="rows[{{ $id }}][eligible]" value="0">
                                                <input type="checkbox" name="rows[{{ $id }}][eligible]" value="1" @checked($r['eligible']) aria-label="{{ $r['user']->name }} takes annual leave">
                                            @else
                                                {{ $r['eligible'] ? 'Yes' : 'No' }}
                                            @endif
                                        </td>
                                        <td class="border px-1">@if ($editing)<input name="rows[{{ $id }}][note]" value="{{ $r['note'] }}" maxlength="200" class="{{ $field }} w-40" aria-label="Note for {{ $r['user']->name }}">@else{{ $r['note'] }}@endif</td>
                                    </tr>
                                @endforeach
                            @empty
                                <tr><td colspan="23" class="border p-4 text-center text-gray-500">No employees found.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($editing && $rows->isNotEmpty())
                    <div class="mt-3 flex justify-end px-4 sm:px-0">
                        <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm">Save changes</button>
                    </div>
                @endif
            </form>
        </div>
    </div>
</x-app-layout>
