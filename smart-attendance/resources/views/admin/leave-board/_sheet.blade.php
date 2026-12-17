{{-- The paper "LEAVE SUMMARY - <year>" (same layout as LeaveYearExport): black borders, months across, grouped by company. --}}
<style>
    .ls { font-family: Arial, Helvetica, sans-serif; color: #000; font-size: 8pt; }
    .ls h1 { text-align: center; font-size: 13pt; font-weight: bold; text-decoration: underline; margin: 0 0 2mm; }
    .ls .ls-top { display: flex; justify-content: space-between; font-weight: bold; margin-bottom: 1.5mm; }
    .ls .ls-top .ls-note { font-style: italic; }
    .ls table { border-collapse: collapse; width: 100%; table-layout: fixed; min-width: 1100px; }
    .ls th, .ls td { border: 1px solid #000; padding: 1px 2px; vertical-align: top; }
    .ls thead th { text-align: center; vertical-align: middle; font-weight: bold; }
    .ls thead { display: table-header-group; }
    .ls tr { break-inside: avoid; page-break-inside: avoid; }
    .ls td.n, .ls td.num { text-align: center; vertical-align: middle; }
    .ls td.name b { display: block; }
    .ls td.m div { white-space: nowrap; }
    .ls tr.grp td { font-weight: bold; text-decoration: underline; }
    .ls td.none { text-align: center; vertical-align: middle; font-weight: bold; }
    .ls .ls-foot { display: grid; grid-template-columns: 1.3fr 1fr 1fr; gap: 6mm; margin-top: 4mm; align-items: start; }
    .ls .ls-foot p { margin: 0; }
    .ls .ls-box { border: 1px solid #000; padding: 2mm 3mm; min-height: 24mm; }
    .ls .ls-box p + p { margin-top: 1.5mm; }
    .ls .u { text-decoration: underline; font-weight: bold; }
</style>
@php($headers = \App\Exports\LeaveYearExport::headers($year))
<div class="ls" data-testid="leave-sheet">
    <h1>LEAVE SUMMARY - {{ $year }}</h1>
    <div class="ls-top">
        <span class="ls-note">*ALL LEAVE applied is subject to Management's approval</span>
        <span>Updated as at: {{ $asOf->format('j F Y') }}</span>
    </div>
    <table>
        <colgroup>
            <col style="width: 26px"><col style="width: 150px">
            @for ($m = 1; $m <= 12; $m++)<col>@endfor
            <col style="width: 46px"><col style="width: 46px"><col style="width: 46px"><col style="width: 40px"><col style="width: 40px">
        </colgroup>
        <thead>
            <tr>@foreach ($headers as $h)<th>{{ $h }}</th>@endforeach</tr>
        </thead>
        <tbody>
            @php($n = 0)
            @forelse ($groups as $group => $rows)
                <tr class="grp"><td></td><td>{{ $group }}</td>@for ($i = 0; $i < 17; $i++)<td></td>@endfor</tr>
                @foreach ($rows as $row)
                    <tr>
                        <td class="n">{{ ++$n }}</td>
                        <td class="name"><b>{{ $row['user']->label() }}</b>Join Date : {{ $row['join_date']?->format('d.m.y') }}</td>
                        @for ($m = 1; $m <= 12; $m++)
                            <td class="m">@foreach ($row['cells'][$m] as $line)<div>{{ $line }}</div>@endforeach</td>
                        @endfor
                        @if ($row['eligible'])
                            <td class="num">{{ $row['carried'] }}</td>
                            <td class="num">{{ $row['entitled'] }}</td>
                            <td class="num">{{ $row['ent_btd'] }}</td>
                            <td class="num">{{ $row['alt'] }}</td>
                            <td class="num">{{ $row['mct'] }}</td>
                        @else
                            <td class="none" colspan="5">NO ENTITLEMENT</td>
                        @endif
                    </tr>
                @endforeach
            @empty
                <tr><td colspan="19" class="n">No employees.</td></tr>
            @endforelse
        </tbody>
    </table>
    <div class="ls-foot">
        <div>
            <p class="u">Notes :</p>
            @foreach (\App\Exports\LeaveYearExport::LEGEND as $line)<p>{{ $line }}</p>@endforeach
        </div>
        <div>
            @foreach (\App\Exports\LeaveYearExport::MONDAY_NOTE as $line)<p @if ($loop->first) class="u" @endif>{{ $line }}</p>@endforeach
        </div>
        <div class="ls-box">
            <p class="u">*Send to AG Every Monday</p>
            <p>Updated by: {{ $updatedBy }}</p>
            <p>Updated as at: {{ $asOf->format('j F Y') }}</p>
            <p>AG Acknowledgement:</p>
        </div>
    </div>
</div>
