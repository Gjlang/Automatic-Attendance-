@if ($print)
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Leave summary {{ $year }}</title>
    <style>
        @page { size: A4 landscape; margin: 7mm; }
        body { margin: 0; }
        .toolbar { padding: 8px; background: #f5f5f5; border-bottom: 1px solid #ddd; display: flex; gap: 8px; align-items: center; font: 13px Arial, sans-serif; }
        .toolbar button, .toolbar a { padding: 6px 12px; border: 1px solid #999; border-radius: 6px; background: #fff; color: #111; text-decoration: none; cursor: pointer; }
        .page { padding: 4mm; overflow-x: auto; }
        @media print { .toolbar { display: none; } .page { padding: 0; overflow: visible; } .ls table { min-width: 0; } }
    </style>
    @vite(['resources/js/app.js'])
</head>
<body>
    <div class="toolbar">
        <button type="button" data-print>Print</button>
        <a href="{{ route('admin.leave-board.year', ['year' => $year]) }}">Back</a>
        <span>Chrome: Layout "Landscape".</span>
    </div>
    <div class="page">@include('admin.leave-board._sheet')</div>
</body>
</html>
@else
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Leave summary, whole year</h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-[100rem] mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin.leave-board._tabs')
            <x-flash />
            <form method="GET" class="flex flex-wrap items-center gap-2 text-sm px-4 sm:px-0">
                <label for="year" class="text-gray-700">Year</label>
                <input id="year" type="number" name="year" value="{{ $year }}" min="2000" max="2100" class="w-24 rounded-lg border-gray-300 text-sm" data-autosubmit>
                <a href="{{ route('admin.leave-board.year', ['year' => $year, 'print' => 1]) }}" class="px-3 py-2 rounded-lg border border-gray-300 bg-white">Print view</a>
                <a href="{{ route('admin.leave-board.export', ['year' => $year]) }}" class="px-3 py-2 rounded-lg bg-green-700 text-white">Excel</a>
                <span class="text-gray-500">Working days only (weekends, days off and public holidays are not counted). ENT BTD = annual leave earned by completed months.</span>
            </form>
            <div class="bg-white shadow rounded-xl p-3 overflow-x-auto">@include('admin.leave-board._sheet')</div>
        </div>
    </div>
</x-app-layout>
@endif
