@props(['name', 'ask'])

<section {{ $attributes->class(['setup-step']) }} data-setup-step="{{ $name }}" aria-labelledby="setup-ask-{{ $name }}" hidden>
    <h3 class="setup-step__ask" id="setup-ask-{{ $name }}">{{ $ask }}</h3>
    {{ $slot }}
</section>
