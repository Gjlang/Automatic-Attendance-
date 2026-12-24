{{-- Admin > Leave tabs. Scrolls sideways on a phone instead of wrapping. --}}
@php
    $tabs = [
        'records' => ['Leave records', route('admin.leaves.index')],
        'past' => ['Past leave forms', route('admin.leaves.index', ['past' => 1])],
        'board' => ['Leave roster', route('admin.leave-board.index', ['year' => $year ?? null])],
    ];
    if (! auth()->user()->can('manage-employees')) { // Management role: only their read-only whole-year page
        $tabs = ['year' => ['Leave summary (whole year)', route('admin.leave-board.year', ['year' => $year ?? null])]];
    }
@endphp
<nav class="flex gap-1 overflow-x-auto border-b border-gray-200 text-sm print:hidden" aria-label="Leave sections">
    @foreach ($tabs as $key => [$label, $url])
        <a href="{{ $url }}" @if ($tab === $key) aria-current="page" @endif
           class="whitespace-nowrap px-3 py-2 -mb-px border-b-2 {{ $tab === $key ? 'border-indigo-600 text-indigo-700 font-medium' : 'border-transparent text-gray-600 hover:text-gray-900' }}">{{ $label }}</a>
    @endforeach
</nav>
