{{-- Plain-language error page (Laravel's minimal layout) with a way back. --}}
@extends('errors::minimal')

@section('title', 'Page expired')
@section('code', '419')
@section('message')
    The page was open too long. Go back, reload the page and try again. <a href="{{ url('/dashboard') }}" style="text-decoration: underline">Go to the home page</a>
@endsection
