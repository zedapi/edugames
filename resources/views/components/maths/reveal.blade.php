@props(['label', 'name' => null, 'answer' => null, 'text' => null])
<details class="maths-reveal">
    <summary><span>{{ $label }}@if ($name !== null)<span class="sr-only">: {{ $name }}</span>@endif</span><x-menu.icon name="chevron-down" class="h-5 w-5" aria-hidden="true" /></summary>
    <div class="maths-reveal__body">
        @if ($answer !== null)
            <p class="maths-answer"><x-maths.calc :value="$answer" /></p>
        @endif
        @if ($text !== null)
            <p><x-maths.text :value="$text" /></p>
        @endif
    </div>
</details>
