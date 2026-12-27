@props(['items', 'section'])
<ol class="maths-tasks">
    @foreach ($items as $item)
        <li>
            @if ($item['older'] ?? false)
                <p class="maths-older">{{ __('maths.older') }}</p>
            @endif
            <p class="maths-task"><x-maths.text :value="$item['task']" /></p>
            <x-maths.reveal :label="__('maths.show_answer')" :name="__('maths.answer_of', ['section' => $section, 'number' => $loop->iteration])" :answer="$item['answer']" :text="$item['reason']" />
        </li>
    @endforeach
</ol>
