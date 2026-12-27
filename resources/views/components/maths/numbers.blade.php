@props(['scene', 'name'])
<details class="maths-reveal">
    <summary><span>{{ __('maths.table_numbers') }}<span class="sr-only">: {{ $name }}</span></span><x-menu.icon name="chevron-down" class="h-5 w-5" aria-hidden="true" /></summary>
    <div class="maths-reveal__body">
        <x-maths.table
            :caption="__('maths.table_numbers')"
            :hide-caption="true"
            :rows="array_map(fn (array $bar): array => [$bar['name'], $bar['value'].' '.$scene['unit']], $scene['bars'])" />
    </div>
</details>
