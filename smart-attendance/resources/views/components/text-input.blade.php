@props(['disabled' => false])

@if ($attributes->get('type') === 'password')
    {{-- Password with a Show / Hide button (works without JS too: then it simply stays hidden). --}}
    <div {{ $attributes->only('class')->merge(['class' => 'relative']) }} x-data="{ show: false }">
        <input @disabled($disabled) {{ $attributes->except('class')->merge(['class' => 'w-full pe-16 border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm']) }}
               :type="show ? 'text' : 'password'">
        <button type="button" @click="show = ! show" :aria-pressed="show.toString()" x-cloak
                class="absolute inset-y-0 end-0 min-w-[44px] px-3 text-sm font-medium text-indigo-700 hover:text-indigo-900 rounded-e-md"
                :aria-label="show ? 'Hide password' : 'Show password'" x-text="show ? 'Hide' : 'Show'">Show</button>
    </div>
@else
    <input @disabled($disabled) {{ $attributes->merge(['class' => 'border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm']) }}>
@endif
