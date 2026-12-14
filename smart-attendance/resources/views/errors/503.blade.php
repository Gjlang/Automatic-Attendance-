{{-- Plain-language error page (Laravel's minimal layout) with a way back. --}}
@extends('errors::minimal')

@section('title', 'Back soon')
@section('code', '503')
@section('message')
    The system is being updated. Please try again in a few minutes. <a href="{{ url('/dashboard') }}" style="text-decoration: underline">Go to the home page</a>
@endsection
