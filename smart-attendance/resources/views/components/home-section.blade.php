@props(['title', 'subtitle' => null, 'color' => 'indigo'])
@php
    $bar = ['indigo' => 'bg-indigo-600', 'amber' => 'bg-amber-500', 'gray' => 'bg-gray-400'][$color];
@endphp
<section {{ $attributes->merge(['class' => 'space-y-3']) }}>
    <div class="flex items-center gap-3">
        <span class="w-1.5 h-7 rounded-full {{ $bar }}" aria-hidden="true"></span>
        <div>
            <h3 class="text-lg font-semibold text-gray-900">{{ $title }}</h3>
            @if ($subtitle)
                <p class="text-sm text-gray-500">{{ $subtitle }}</p>
            @endif
        </div>
    </div>
    {{ $slot }}
</section>
