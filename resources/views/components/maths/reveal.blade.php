@props(['label', 'name' => null, 'answer' => null, 'text' => null])
<details class="maths-reveal">
    <x-section-page.outlined tag="summary"><span>{{ $label }}@if ($name !== null)<span class="sr-only">: {{ $name }}</span>@endif</span><x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0" aria-hidden="true" /></x-section-page.outlined>
    <div class="maths-reveal__body">
        @if ($answer !== null)
            <p class="maths-answer"><x-maths.calc :value="$answer" /></p>
        @endif
        @if ($text !== null)
            <p><x-maths.text :value="$text" /></p>
        @endif
        {{ $slot }}
    </div>
</details>
