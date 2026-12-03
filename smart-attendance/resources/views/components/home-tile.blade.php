@props(['href', 'title', 'text' => null, 'primary' => false, 'color' => 'indigo'])
{{-- color: indigo (attendance) | amber (loans) | gray. Full class names so Tailwind keeps them. --}}
@php
    $primaryClasses = ['indigo' => 'bg-indigo-600 hover:bg-indigo-700', 'amber' => 'bg-amber-500 hover:bg-amber-600', 'gray' => 'bg-gray-700 hover:bg-gray-800'][$color];
@endphp
<a href="{{ $href }}" @class([
    'block rounded-xl p-5 shadow-sm border transition',
    "$primaryClasses text-white border-transparent" => $primary,
    'bg-white border-gray-100 hover:shadow-md hover:border-gray-200' => ! $primary,
])>
    <div class="font-semibold">{{ $title }} {{ $slot }}</div>
    @if ($text)
        <div @class(['text-sm mt-1', 'opacity-90' => $primary, 'text-gray-500' => ! $primary])>{{ $text }}</div>
    @endif
</a>
