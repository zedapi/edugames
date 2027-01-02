@props(['document', 'slide'])
@isset($slide['scene'])
    <x-lessons.scene :scene="$slide['scene']" :alt="$slide['alt']" />
@endisset
<ol class="ls-steps">
    @foreach ($slide['steps'] as $step)
        <li data-step="{{ $loop->iteration }}"@isset($step['at']) data-at="{{ $step['at'] }}"@endisset><i>{{ $loop->iteration }}</i><span><x-lessons.text :value="$step['text']" /></span>
            @isset($step['math'])
                <b class="ls-calc"><x-lessons.text :value="$step['math']" /></b>
            @endisset
            @isset($step['example'])
                <b class="ls-ex"><x-lessons.text :value="$step['example']" /></b>
            @endisset
        </li>
    @endforeach
</ol>
