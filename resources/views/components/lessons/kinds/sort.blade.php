@props(['document', 'slide'])
@php
    $items = $slide['items'];
    $mode = $slide['mode'];
    $keys = \App\Support\MixedOrder::of(count($items), $slide['id']);
    $small = max(array_map(fn (array $item): int => mb_strlen($item['text']), $items)) <= 14;
@endphp
<p class="ls-task"><x-lessons.text :value="$slide['text']" /></p>
@if ($mode === 'baskets')
    <div class="ls-sort" data-sort="baskets">
        <div @class(['ls-pool', 'ls-small' => $small])>
            @foreach ($items as $key => $item)
                <button type="button" class="ls-piece" data-piece="{{ $key }}" data-to="{{ $item['to'] }}" disabled><x-lessons.text :value="$item['text']" /></button>
            @endforeach
        </div>
        <div @class(['ls-baskets', 'ls-small' => $small, 'ls-trio' => count($slide['baskets']) === 3]) style="--c:{{ count($slide['baskets']) }}">
            @foreach ($slide['baskets'] as $place => $name)
                <div class="ls-basket"><button type="button" data-place="{{ $place }}" disabled><x-lessons.text :value="$name" /></button><div></div></div>
            @endforeach
        </div>
    </div>
@elseif ($mode === 'pairs')
    <ol class="ls-pairs" data-sort="pairs">
        @foreach ($items as $key => $item)
            <li><button type="button" class="ls-piece" data-piece="{{ $key }}" disabled><x-lessons.text :value="$item['text']" /></button><button type="button" class="ls-piece ls-to" data-place="{{ $keys[$key] }}" disabled><x-lessons.text :value="$items[$keys[$key]]['match']" /></button></li>
        @endforeach
    </ol>
@else
    <div class="ls-order" data-sort="order">
        <ol>
            @foreach ($items as $item)
                <li><i>{{ $loop->iteration }}</i><span class="ls-hole"></span></li>
            @endforeach
        </ol>
        <div>
            @foreach ($keys as $key)
                <button type="button" class="ls-piece" data-piece="{{ $key }}" disabled><x-lessons.text :value="$items[$key]['text']" /></button>
            @endforeach
        </div>
    </div>
@endif
<p class="ls-hint" hidden>{{ __("lessons.present.hint.{$mode}") }}</p>
<p class="ls-why" hidden><x-lessons.text :value="$slide['why'] ?? __('lessons.present.sorted')" /></p>
