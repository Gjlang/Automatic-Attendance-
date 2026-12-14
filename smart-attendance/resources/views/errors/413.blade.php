{{-- Plain-language error page (Laravel's minimal layout) with a way back. --}}
@extends('errors::minimal')

@section('title', 'File too large')
@section('code', '413')
@section('message')
    The files you sent are too large. Go back, attach smaller files (each one smaller than the limit shown on the form) and send again. <a href="{{ url('/dashboard') }}" style="text-decoration: underline">Go to the home page</a>
@endsection
