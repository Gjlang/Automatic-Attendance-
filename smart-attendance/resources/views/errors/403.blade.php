{{-- Plain-language error page (Laravel's minimal layout) with a way back. --}}
@extends('errors::minimal')

@section('title', 'Not allowed')
@section('code', '403')
@section('message')
    {{ $exception->getMessage() ?: 'You do not have access to this page. If you think you should, ask HR.' }} <a href="{{ url('/dashboard') }}" style="text-decoration: underline">Go to the home page</a>
@endsection
