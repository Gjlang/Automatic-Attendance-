{{-- Admin > Leave tabs. Scrolls sideways on a phone instead of wrapping. --}}
@php
    $tabs = [
        'records' => ['Leave records', route('admin.leaves.index')],
        'board' => ['Leave roster', route('admin.leave-board.index', ['year' => $year ?? null])],
        'year' => ['Whole year', route('admin.leave-board.year', ['year' => $year ?? null])],
        'types' => ['Leave types', route('admin.leaves.index').'#leave-types'],
        'rules' => ['Rules', route('admin.leave-board.rules', ['year' => $year ?? null])],
        'reports' => ['Reports', route('admin.leave-reports.index')],
        'sop' => ['SOP videos', route('admin.sop-videos.index')],
    ];
    if (! auth()->user()->can('manage-employees')) {
        $tabs = array_intersect_key($tabs, ['year' => true]); // Management role: read-only Whole year only
    }
@endphp
<nav class="flex gap-1 overflow-x-auto border-b border-gray-200 text-sm print:hidden" aria-label="Leave sections">
    @foreach ($tabs as $key => [$label, $url])
        <a href="{{ $url }}" @if ($tab === $key) aria-current="page" @endif
           class="whitespace-nowrap px-3 py-2 -mb-px border-b-2 {{ $tab === $key ? 'border-indigo-600 text-indigo-700 font-medium' : 'border-transparent text-gray-600 hover:text-gray-900' }}">{{ $label }}</a>
    @endforeach
</nav>
