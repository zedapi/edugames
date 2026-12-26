@props(['label' => null, 'step' => null, 'role' => 'radiogroup'])

<div {{ $attributes->class(['setup-group']) }}>
    @if ($label)
        <p class="setup-group__label" aria-hidden="true">{{ $label }}</p>
    @endif
    <div class="setup-options" role="{{ $role }}" @if ($label) aria-label="{{ $label }}" @else aria-labelledby="setup-ask-{{ $step }}" @endif>{{ $slot }}</div>
</div>
