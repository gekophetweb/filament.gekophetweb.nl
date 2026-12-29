@props(['name', 'count'])
{{-- The share link's colors of one filament type, open until collapsed. The "extra" slot goes after the count. --}}
<details open {{ $attributes }}>
    <summary class="cursor-pointer text-sm font-medium">
        {{ $name }}
        <span class="text-xs font-normal text-stone-500">{{ $count }} {{ \Illuminate\Support\Str::plural('color', $count) }} {{ $extra ?? '' }}</span>
    </summary>
    <div class="mt-2">{{ $slot }}</div>
</details>
