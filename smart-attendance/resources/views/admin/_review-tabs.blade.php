{{-- Review queue and Corrections: one Home tile, these tabs on both pages. --}}
@php
    $reviewTabs = array_filter([
        auth()->user()->can('review-attendance') ? ['Review queue', 'admin.review.index', 'admin.review.*'] : null,
        auth()->user()->can('correct-attendance') ? ['Corrections', 'admin.corrections.index', 'admin.corrections.*'] : null,
    ]);
@endphp
<nav class="flex gap-1 overflow-x-auto border-b border-gray-200 text-sm print:hidden" aria-label="Review and corrections">
    @foreach ($reviewTabs as [$label, $route, $active])
        @php($on = request()->routeIs($active))
        <a href="{{ route($route) }}" @if ($on) aria-current="page" @endif
           class="whitespace-nowrap px-3 py-2 -mb-px border-b-2 {{ $on ? 'border-indigo-600 text-indigo-700 font-medium' : 'border-transparent text-gray-600 hover:text-gray-900' }}">{{ $label }}</a>
    @endforeach
</nav>
