@props(['name', 'items'])

@if ($items !== [])
    <nav class="lessons-choices" aria-label="{{ $name }}" x-data x-init="$nextTick(() => { const chosen = $el.querySelector('[aria-current]'); if (chosen) $el.scrollLeft = chosen.offsetLeft - ($el.clientWidth - chosen.offsetWidth) / 2 })">
        @foreach ($items as $item)
            <a href="{{ $item['url'] }}" @if ($item['current']) aria-current="true" @endif>{{ $item['name'] }}</a>
        @endforeach
    </nav>
@endif
