@props(['lines', 'class' => ''])
<ol class="ls-lines {{ $class }}">
    @foreach ($lines as $line)
        <li data-step="{{ $loop->iteration }}"><i>{{ $loop->iteration }}</i><span><x-lessons.text :value="$line" /></span></li>
    @endforeach
</ol>
