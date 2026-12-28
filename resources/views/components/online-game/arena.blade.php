@props(['live' => true, 'moment' => 'scene', 'text' => null, 'sizes' => null])

@php
    $heights = ['scene' => 612, 'blue-pull' => 598, 'red-pull' => 578, 'blue-win' => 603, 'red-win' => 630];
    $moment = array_key_exists($moment, $heights) ? $moment : 'scene';
    $live = filter_var($live, FILTER_VALIDATE_BOOL);
    $sizes ??= $live
        ? '(orientation: landscape) and (max-height: 500px) 35vw, (max-width: 639.98px) 70vw, (min-width: 1440px) 900px, 60vw'
        : '(max-width: 639.98px) 92vw, 560px';
    $groundSizes = $live ? '(min-width: 1440px) 1380px, 100vw' : '(max-width: 639.98px) 100vw, 640px';
    $picture = static fn (string $name): string => asset("images/games/online-tug/{$name}.webp");
@endphp

<div {{ $attributes->class(['og-arena']) }} data-part="arena" data-moment="{{ $moment }}" data-live="{{ $live ? '1' : '0' }}" role="img" aria-label="{{ $text ?? __('games.online_title') }}">
    <div class="og-arena__scene">
        <div class="og-arena__ground">
            <img src="{{ $picture('ground') }}" srcset="{{ $picture('ground-900') }} 900w, {{ $picture('ground') }} 1400w" sizes="{{ $groundSizes }}" width="1400" height="933" alt="" decoding="async">
        </div>
        <div class="og-arena__travel" data-arena-travel>
            <div class="og-arena__lean" data-arena-lean>
                @foreach ($heights as $name => $height)
                    @php($prefix = $name === $moment ? '' : 'data-')
                    <img class="og-arena__frame" data-frame="{{ $name }}" {{ $prefix }}sizes="{{ $sizes }}" {{ $prefix }}srcset="{{ $picture($name.'-700') }} 700w, {{ $picture($name) }} 1100w" {{ $prefix }}src="{{ $picture($name) }}" width="1100" height="{{ $height }}" alt="" decoding="async">
                @endforeach
            </div>
        </div>
    </div>
</div>
