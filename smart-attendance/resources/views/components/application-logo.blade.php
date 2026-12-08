{{-- Company logo (public/images/logo.jpg). Size it with h-* and w-auto. --}}
<img src="{{ asset('images/logo.jpg') }}" alt="{{ config('app.name') }}" width="438" height="122" {{ $attributes->merge(['class' => 'object-contain']) }}>
