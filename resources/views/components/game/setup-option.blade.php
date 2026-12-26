@props(['name', 'value' => '', 'type' => 'radio', 'checked' => false, 'disabled' => false])

<label {{ $attributes->class(['setup-option']) }}>
    <input class="setup-option__input" type="{{ $type }}" name="{{ $name }}" value="{{ $value }}" autocomplete="off" @checked($checked) @disabled($disabled)>
    {{ $slot }}
</label>
