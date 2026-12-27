@props(['document', 'slide'])
<ol class="ls-lines ls-practice">
    @foreach ($slide['items'] as $item)
        <li><i>{{ $loop->iteration }}</i><span><x-lessons.text :value="$item['text']" /></span><b class="{{ $document['subject'] === 'matematika' ? 'ls-calc' : 'ls-ex' }} ls-ans" data-step="{{ $loop->iteration }}"><x-lessons.text :value="$item['answer']" /></b></li>
    @endforeach
</ol>
