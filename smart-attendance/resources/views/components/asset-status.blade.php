@props(['status'])
@php
    [$label, $classes] = match ($status) {
        'available' => ['Available', 'bg-green-100 text-green-800'],
        'borrowed' => ['Borrowed', 'bg-amber-100 text-amber-800'],
        'reserved' => ['Booked ahead', 'bg-blue-100 text-blue-800'],
        'overdue' => ['Overdue', 'bg-red-100 text-red-800'],
        'late' => ['Returned late', 'bg-red-50 text-red-700'],
        'pending' => ['Pending', 'bg-gray-100 text-gray-700'],
        'returned' => ['Returned', 'bg-green-50 text-green-700'],
        'rejected', 'cancelled' => [ucfirst($status), 'bg-gray-100 text-gray-500'],
        default => [ucfirst($status), 'bg-gray-100 text-gray-700'],
    };
@endphp
<span {{ $attributes->merge(['class' => "inline-block px-2 py-0.5 rounded-full text-xs font-medium whitespace-nowrap {$classes}"]) }}>{{ $label }}</span>
