{{-- Admin > Settings tabs: general settings plus the leave set-up pages (types, rules, reports, SOP videos). --}}
@php
    $u = auth()->user();
    $settingsTabs = array_filter([
        'general' => $u->can('manage-settings') ? ['General', route('admin.settings.edit')] : null,
        'types' => $u->can('manage-employees') ? ['Leave types', route('admin.leave-types.index')] : null,
        'rules' => $u->can('manage-employees') ? ['Leave rules', route('admin.leave-board.rules', ['year' => $year ?? null])] : null,
        'reports' => $u->can('manage-employees') ? ['Leave reports', route('admin.leave-reports.index')] : null,
        'sop' => $u->can('manage-employees') ? ['SOP videos', route('admin.sop-videos.index')] : null,
    ]);
@endphp
<nav class="flex gap-1 overflow-x-auto border-b border-gray-200 text-sm print:hidden" aria-label="Settings pages">
    @foreach ($settingsTabs as $key => [$label, $url])
        <a href="{{ $url }}" @if ($tab === $key) aria-current="page" @endif
           class="whitespace-nowrap px-3 py-2 -mb-px border-b-2 {{ $tab === $key ? 'border-indigo-600 text-indigo-700 font-medium' : 'border-transparent text-gray-600 hover:text-gray-900' }}">{{ $label }}</a>
    @endforeach
</nav>
