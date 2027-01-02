@props(['document', 'slide'])
@php
    $items = $slide['items'];
    $longestOf = fn (string $name): int => max(array_map(fn (array $item): int => mb_strlen(str_replace('`', '', $item[$name])), $items));
    [$longest, $answer] = [$longestOf('text'), $longestOf('answer')];
    $drawn = max(array_map(fn (array $item): int => mb_strlen((string) preg_replace('/'.\App\Support\LessonText::FRACTION.'/u', '00', str_replace('`', '', $item['text']))), $items));
    $room = $document['art'][$slide['art']]['free'][2] * 16 - 76;
    $letters = fn (int $columns, int $length): float => (($room - ($columns - 1) * 18) / $columns - 44) / (0.58 * $length);
    $fits = fn (int $columns): bool => $letters($columns, $longest) >= 42 && $letters($columns, $answer) >= 34;
    $columns = count($items) === 8 && $fits(4) ? 4 : (count($items) === 6 && $fits(3) ? 3 : 2);
    $size = max(34, min(count($items) === 4 ? 72 : 60, $letters($columns, $longest)));
    $height = [1 => 240, 2 => 230, 3 => 172, 4 => mb_strlen($slide['text']) > 44 ? 120 : 132][intdiv(count($items), $columns)];
    $tall = str_contains(json_encode($items, JSON_UNESCAPED_SLASHES), '/');
    $big = max(34, min(96, $tall ? ($height - 48) / 2.1 : ($height - 74) / 1.1, $letters($columns, $answer + ($tall ? $longest * 0.35 : 0))));
@endphp
<p class="ls-task"><x-lessons.text :value="$slide['text']" /></p>
<ol @class(['ls-cards', 'ls-long' => $drawn > 11]) style="--c:{{ $columns }};--h:{{ $height }};--f:{{ number_format($size, 1, '.', '') }};--a:{{ number_format($big, 1, '.', '') }}">
    @foreach ($items as $item)
        <li><button type="button" class="ls-flip" data-card="{{ $loop->index }}" disabled><span class="ls-front"><span><x-lessons.text :value="$item['text']" /></span></span><span class="ls-back" hidden><span class="ls-asked" aria-hidden="true"><x-lessons.text :value="$item['text']" /></span><b><x-lessons.text :value="$item['answer']" /></b></span></button></li>
    @endforeach
</ol>
