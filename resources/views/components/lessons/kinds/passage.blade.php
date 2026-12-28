@props(['document', 'slide'])
<div class="ls-passage ls-g{{ $document['grade'] }}">
    @foreach ($slide['lines'] as $line)
        <p>{{ $line }}</p>
    @endforeach
</div>
