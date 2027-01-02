@props(['document', 'slide'])
@isset($slide['math'])
    <p @class(['ls-formula', 'ls-long' => mb_strlen($slide['math']) > 21])><x-lessons.text :value="$slide['math']" /></p>
@else
    <p @class(['ls-formula', 'ls-words', 'ls-long' => mb_strlen($slide['example']) > 20])><x-lessons.text :value="$slide['example']" /></p>
@endisset
<x-lessons.lines :lines="$slide['lines']" />
