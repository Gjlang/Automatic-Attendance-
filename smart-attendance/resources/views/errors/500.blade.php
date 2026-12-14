{{-- Plain-language error page (Laravel's minimal layout) with a way back. --}}
@extends('errors::minimal')

@section('title', 'Something went wrong')
@section('code', '500')
@section('message')
    Something went wrong on our side. Please try again in a minute. If it keeps happening, tell HR. <a href="{{ url('/dashboard') }}" style="text-decoration: underline">Go to the home page</a>
@endsection
