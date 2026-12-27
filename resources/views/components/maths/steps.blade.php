@props(['steps', 'pictures'])
<ol class="maths-steps">
    @foreach ($steps as $step)
        <li>
            <p><x-maths.text :value="$step['text']" /></p>
            @isset($step['math'])
                <p class="maths-math"><x-maths.calc :value="$step['math']" /></p>
            @endisset
            @isset($step['picture'])
                <x-maths.picture :picture="$step['picture']" :pictures="$pictures" />
            @endisset
        </li>
    @endforeach
    {{ $slot }}
</ol>
