{{-- Shared Back button. Fallback (no same-site history): this route's section index ("admin.x.edit" -> "admin.x.index"), else the dashboard. --}}
@php
    $name = request()->route()?->getName() ?? '';
    $parent = preg_replace('/\.[^.]+$/', '.index', $name);
    try {
        $fallback = $parent !== $name && Route::has($parent) ? route($parent) : route('dashboard');
    } catch (\Throwable $e) {
        $fallback = route('dashboard'); // that index needs parameters we do not have
    }
@endphp
<a href="{{ $fallback }}" onclick="event.preventDefault(); window.goBack(this.href)" data-testid="back-button"
   class="inline-flex items-center gap-1 min-h-[44px] min-w-[44px] -ms-2 px-2 rounded-xl text-sm font-medium text-gray-700 hover:text-brand-700 hover:bg-gray-100">
    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M12.7 4.3a1 1 0 010 1.4L8.4 10l4.3 4.3a1 1 0 01-1.4 1.4l-5-5a1 1 0 010-1.4l5-5a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
    Back
</a>
