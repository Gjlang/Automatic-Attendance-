@props(['status'])
@php
    // One badge style per state (text colours chosen for AA contrast on their background).
    [$label, $classes] = match ($status) {
        'available' => ['Available', 'bg-green-50 text-green-800 ring-green-600/30'],
        'approved' => ['Approved', 'bg-green-50 text-green-800 ring-green-600/30'],
        'borrowed' => ['On loan', 'bg-amber-50 text-amber-900 ring-amber-600/30'],
        'reserved' => ['Booked ahead', 'bg-blue-50 text-blue-800 ring-blue-600/30'],
        'overdue' => ['Overdue', 'bg-red-100 text-red-800 ring-red-600/40'],
        'late' => ['Returned late', 'bg-red-50 text-red-800 ring-red-600/30'],
        'pending' => ['Pending', 'bg-yellow-50 text-yellow-900 ring-yellow-600/40'],
        'returned' => ['Returned', 'bg-gray-50 text-gray-800 ring-gray-500/30'],
        'return_requested' => ['Return waiting for confirmation', 'bg-yellow-50 text-yellow-900 ring-yellow-600/40'],
        'rejected' => ['Rejected', 'bg-rose-50 text-rose-800 ring-rose-600/30'],
        'cancelled' => ['Cancelled', 'bg-gray-100 text-gray-700 ring-gray-500/30'],
        'low' => ['Low stock', 'bg-orange-50 text-orange-900 ring-orange-600/40'],
        default => [ucfirst((string) $status), 'bg-gray-100 text-gray-700 ring-gray-500/30'],
    };
@endphp
<span {{ $attributes->merge(['class' => "badge {$classes}"]) }}>{{ $label }}</span>
