@props(['lesson', 'slides'])
@php
    $document = $lesson->document;
    $sections = collect($slides)->map(fn (array $slide, int $index): array => [...$slide, 'number' => $index + 1])->groupBy('section');
    $joined = fn (array $texts): string => implode('; ', array_map(fn (string $text): string => rtrim($text, '.'), $texts));
    $sentence = fn (string $text): string => preg_match('/[.!?]\z/', $text) === 1 ? $text : $text.'.';
    $told = fn (array $texts): string => implode(' ', array_map($sentence, $texts));
    $pieces = fn (array $slide): array => match ($slide['mode']) {
        'baskets' => array_map(
            fn (string $name, int $place): string => $name.': '.$joined(array_column(array_filter($slide['items'], fn (array $item): bool => $item['to'] === $place), 'text')),
            $slide['baskets'],
            array_keys($slide['baskets']),
        ),
        'pairs' => array_map(fn (array $item): string => $item['text'].' → '.$item['match'], $slide['items']),
        default => array_map(fn (array $item, int $place): string => ($place + 1).') '.$item['text'], $slide['items'], array_keys($slide['items'])),
    };
@endphp
<article class="lesson-plan">
    <header>
        <p class="lesson-plan-mark"><img src="{{ asset('images/logo/icon-b.svg') }}" alt="">edugames.uz</p>
        <p>{{ __('lessons.present.plan.title') }}</p>
        <h2><x-lessons.text :value="$lesson->title" /></h2>
        <p>{{ implode(__('lessons.present.between'), [
            __('lessons.present.grade', ['number' => $document['grade']]),
            __('lessons.present.subjects.'.$document['subject']),
            ...(isset($document['quarter']) ? [__('lessons.present.plan.quarter', ['number' => $document['quarter']])] : []),
            __('lessons.present.plan.minutes', ['count' => $document['minutes']]),
        ]) }}</p>
    </header>
    @foreach ($sections as $section => $group)
        <section>
            <h3><x-lessons.text :value="$document['sections'][$section] ?? ''" /></h3>
            @foreach ($group as $slide)
                <div class="lesson-plan-slide">
                    <h4>{{ $slide['number'] }}. <x-lessons.text :value="$slide['title']" /></h4>
                    @isset($slide['text'])
                        <p><x-lessons.text :value="$slide['text']" />@if ($slide['kind'] === 'task') ({{ __('lessons.present.plan.minutes', ['count' => $slide['minutes']]) }})@endif</p>
                    @endisset
                    @switch($slide['kind'])
                        @case('rule')
                            <p><b><x-lessons.text :value="$slide['math'] ?? $slide['example']" /></b></p>
                            <p><x-lessons.text :value="$told($slide['lines'])" /></p>
                            @break
                        @case('explain')
                        @case('passage')
                            <p><x-lessons.text :value="$told($slide['lines'])" /></p>
                            @break
                        @case('goals')
                        @case('finish')
                            <p><x-lessons.text :value="$told($slide['items'])" /></p>
                            @break
                        @case('steps')
                            <ol>
                                @foreach ($slide['steps'] as $step)
                                    <li><x-lessons.text :value="$step['text']" />@if (isset($step['math']) || isset($step['example'])) <b><x-lessons.text :value="$step['math'] ?? $step['example']" /></b>@endif</li>
                                @endforeach
                            </ol>
                            @break
                        @case('think')
                            <p class="lesson-plan-answer"><b>{{ __('lessons.present.plan.answer') }}:</b> <x-lessons.text :value="$slide['answer']" /></p>
                            @break
                        @case('quiz')
                            @php($right = collect($slide['options'])->firstWhere('correct', true))
                            <p class="lesson-plan-answer"><b>{{ __('lessons.present.plan.right') }}:</b> <x-lessons.text :value="$sentence($right['text'])" /> <x-lessons.text :value="$right['why']" /></p>
                            @break
                        @case('mistake')
                            <p><s><x-lessons.text :value="$slide['wrong']" /></s></p>
                            <p class="lesson-plan-answer"><b>{{ __('lessons.present.plan.right') }}:</b> <x-lessons.text :value="$sentence($slide['right'])" /> <x-lessons.text :value="$slide['why']" /></p>
                            @break
                        @case('practice')
                            <ol>
                                @foreach ($slide['items'] as $item)
                                    <li><x-lessons.text :value="$item['text']" /> <span class="lesson-plan-answer"><b>{{ __('lessons.present.plan.answer') }}:</b> <x-lessons.text :value="$item['answer']" /></span></li>
                                @endforeach
                            </ol>
                            @break
                        @case('build')
                            <p class="lesson-plan-answer"><b>{{ __('lessons.present.plan.answer') }}:</b> <x-lessons.text :value="$sentence(app(\App\Services\Lessons\LessonScenes::class)->answer($slide['scene'], $lesson->language))" /> <x-lessons.text :value="$slide['why']" /></p>
                            @break
                        @case('cards')
                            <ul>
                                @foreach ($slide['items'] as $item)
                                    <li><x-lessons.text :value="$item['text']" /> → <span class="lesson-plan-answer"><x-lessons.text :value="$item['answer']" /></span></li>
                                @endforeach
                            </ul>
                            @break
                        @case('sort')
                            <p class="lesson-plan-answer"><b>{{ __('lessons.present.plan.answer') }}:</b></p>
                            <ul class="lesson-plan-answer">
                                @foreach ($pieces($slide) as $piece)
                                    <li><x-lessons.text :value="$piece" /></li>
                                @endforeach
                            </ul>
                            @break
                    @endswitch
                    @isset($slide['homework'])
                        <p><b>{{ __('lessons.present.plan.homework') }}:</b> <x-lessons.text :value="$joined($slide['homework'])" /></p>
                    @endisset
                    @isset($slide['notes'])
                        <p class="lesson-plan-note"><b>{{ __('lessons.present.plan.note') }}:</b> <x-lessons.text :value="$slide['notes']" /></p>
                    @endisset
                </div>
            @endforeach
        </section>
    @endforeach
</article>
