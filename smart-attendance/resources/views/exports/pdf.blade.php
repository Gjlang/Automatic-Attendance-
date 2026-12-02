<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { size: A4 landscape; margin: 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8pt; color: #111; }
        h1 { font-size: 13pt; margin: 0 0 4px; }
        .meta { color: #555; margin-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 3px 4px; text-align: left; vertical-align: top; word-wrap: break-word; }
        th { background: #f1f1f1; }
        .totals td { font-weight: bold; }
    </style>
</head>
<body>
    <h1>{{ config('app.name') }} &middot; {{ $title }}</h1>
    <div class="meta">
        Generated {{ $generatedAt }}
        @foreach ($filters as $k => $v) &middot; {{ $k }}: {{ is_array($v) ? json_encode($v) : $v }} @endforeach
    </div>
    <table>
        <thead><tr>@foreach ($columns as $c)<th>{{ $c }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
            @endforeach
        </tbody>
    </table>
    @if (! empty($totals))
        <table class="totals" style="margin-top:8px; width:auto">
            @foreach ($totals as $k => $v)<tr><td>{{ $k }}</td><td>{{ $v }}</td></tr>@endforeach
        </table>
    @endif
</body>
</html>
