@props(['showErrors' => true])
{{-- The one flash block: green status after an action, red errors. Pages that show errors next to each field pass :show-errors="false". --}}
@if (session('status'))
    <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm" role="status">{{ session('status') }}</div>
@endif
@if ($showErrors && $errors->any())
    <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm" role="alert">
        @foreach ($errors->all() as $error)
            <p>{{ $error }}</p>
        @endforeach
    </div>
@endif
