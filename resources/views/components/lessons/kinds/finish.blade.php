@props(['document', 'slide'])
<x-lessons.lines :lines="$slide['items']" />
@isset($slide['homework'])
    <div @class(['ls-home', 'ls-words' => $document['subject'] !== 'matematika']) data-step="{{ count($slide['items']) + 1 }}">
        <h3>{{ __('lessons.present.homework') }}</h3>
        <p>
            @foreach ($slide['homework'] as $task)
                <span><x-lessons.text :value="$task" /></span>
            @endforeach
        </p>
    </div>
@endisset
