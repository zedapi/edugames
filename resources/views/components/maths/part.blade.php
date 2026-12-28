@props(['pictures', 'title' => null, 'picture' => null, 'strip' => null, 'equation' => [], 'caption' => null, 'first' => false, 'numbers' => false, 'name' => null, 'lead' => null])
@php
    $drawn = isset($pictures[$picture['file'] ?? '']) || $equation !== [];
    $decorated = ! $drawn && isset($pictures[$strip['file'] ?? '']);
    $words = trim((string) $slot) !== '' || ($decorated && $lead !== null);
    $heading = 'text-lg font-semibold text-gray-900 dark:text-white/90';
@endphp
<section {{ $attributes->class(['maths-part']) }}>
    <div @class(['maths-row', 'maths-row--pair' => $drawn || $decorated])>
        @if (($title !== null && ! $first) || $lead !== null)
            <div class="maths-row__lead">
                @if ($title !== null && ! $first)
                    <h2 class="{{ $heading }}">{{ $title }}</h2>
                @endif
                @if (! $decorated)
                    {{ $lead }}
                @endif
            </div>
        @endif
        @if ($drawn || $decorated || $numbers)
            <div class="maths-row__picture">
                @if ($title !== null && $first)
                    <h2 class="{{ $heading }}">{{ $title }}</h2>
                @endif
                @if ($drawn)
                    <x-maths.picture :picture="$picture" :pictures="$pictures" :equation="$equation" :caption="$caption" :first="$first" />
                @elseif ($decorated)
                    <x-maths.strip :strip="$strip" :pictures="$pictures" />
                @endif
                @if ($numbers)
                    <x-maths.numbers :scene="$picture['scene']" :name="$name ?? $title" />
                @endif
            </div>
        @endif
        @if ($words)
            <div class="maths-row__rest">
                @if ($decorated)
                    {{ $lead }}
                @endif
                {{ $slot }}
                @if ($decorated)
                    {{ $tasks ?? '' }}
                @endif
            </div>
        @endif
    </div>
    @if (! $decorated)
        {{ $tasks ?? '' }}
    @endif
    {{ $below ?? '' }}
</section>
