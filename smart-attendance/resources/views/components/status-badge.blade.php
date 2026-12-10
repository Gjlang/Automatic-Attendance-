@props(['status'])
{{-- Every status code as one readable, colour-coded badge (labels and colours: App\Support\Status). --}}
<span {{ $attributes->merge(['class' => 'badge '.\App\Support\Status::classes($status)]) }}>{{ \App\Support\Status::label($status) }}</span>
