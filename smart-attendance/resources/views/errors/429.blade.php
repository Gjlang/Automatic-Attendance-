{{-- Plain-language error page (Laravel's minimal layout) with a way back. --}}
@extends('errors::minimal')

@section('title', 'Too many tries')
@section('code', '429')
@section('message')
    Too many tries in a short time. Wait a minute and try again. <a href="{{ url('/dashboard') }}" style="text-decoration: underline">Go to the home page</a>
@endsection
