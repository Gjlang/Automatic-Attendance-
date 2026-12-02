@props(['data', 'title', 'unit' => '', 'max' => null])
{{-- Inline SVG bar chart, no JavaScript. The same numbers are in a table for screen readers and as a fallback. --}}
@php
    $data = collect($data)->values();
    $top = $max ?? max(1, (float) $data->max('value'));
    $w = 600; $h = 160; $pad = 24;
    $bw = $data->count() ? ($w - $pad) / $data->count() : 0;
@endphp
<figure class="bg-white shadow rounded-xl p-4">
    <figcaption class="font-semibold text-sm mb-2">{{ $title }}</figcaption>
    <svg viewBox="0 0 {{ $w }} {{ $h + 20 }}" class="w-full h-auto" role="img" aria-label="{{ $title }}" preserveAspectRatio="none">
        <line x1="{{ $pad }}" y1="{{ $h }}" x2="{{ $w }}" y2="{{ $h }}" stroke="#d1d5db" />
        <text x="0" y="10" font-size="10" fill="#6b7280">{{ $top }}{{ $unit }}</text>
        @foreach ($data as $i => $point)
            @php($bh = $point['value'] === null ? 0 : max(1, ($point['value'] / $top) * ($h - 14)))
            <rect x="{{ $pad + $i * $bw + 1 }}" y="{{ $h - $bh }}" width="{{ max(1, $bw - 2) }}" height="{{ $bh }}"
                fill="{{ $point['value'] === null ? '#e5e7eb' : '#6366f1' }}" rx="2">
                <title>{{ $point['label'] }}: {{ $point['value'] ?? 'no data' }}{{ $point['value'] !== null ? $unit : '' }}</title>
            </rect>
            @if ($data->count() <= 12 || $i % 5 === 0)
                <text x="{{ $pad + $i * $bw + $bw / 2 }}" y="{{ $h + 14 }}" font-size="9" fill="#6b7280" text-anchor="middle">{{ \Illuminate\Support\Str::limit($point['label'], 10, '') }}</text>
            @endif
        @endforeach
    </svg>
    <details class="mt-2 text-xs">
        <summary class="cursor-pointer text-gray-500">Show as table</summary>
        <table class="mt-1 w-full">
            <caption class="sr-only">{{ $title }}</caption>
            <tbody>
                @foreach ($data as $point)
                    <tr><th class="text-left font-normal pr-2">{{ $point['label'] }}</th><td>{{ $point['value'] ?? '-' }}{{ $point['value'] !== null ? $unit : '' }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </details>
</figure>
