@props(['steps', 'pictures'])
<ol class="maths-steps">
    @foreach ($steps as $step)
        <li @class(['maths-row maths-row--pair' => isset($pictures[$step['picture']['file'] ?? ''])])>
            <div class="maths-row__lead">
                <p><x-maths.text :value="$step['text']" /></p>
                @isset($step['math'])
                    <p class="maths-math"><x-maths.calc :value="$step['math']" /></p>
                @endisset
            </div>
            @isset($step['picture'])
                <div class="maths-row__picture"><x-maths.picture :picture="$step['picture']" :pictures="$pictures" /></div>
            @endisset
        </li>
    @endforeach
    {{ $slot }}
</ol>
