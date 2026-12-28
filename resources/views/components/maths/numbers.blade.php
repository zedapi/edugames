@props(['scene', 'name'])
<x-maths.reveal :label="__('maths.table_numbers')" :name="$name">
    <x-maths.table
        :caption="__('maths.table_numbers')"
        :hide-caption="true"
        :rows="array_map(fn (array $bar): array => [$bar['name'], $bar['value'].' '.$scene['unit']], $scene['bars'])" />
</x-maths.reveal>
