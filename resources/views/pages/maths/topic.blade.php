@extends('layouts.app')

@push('head')
    @vite('resources/css/maths.css')
@endpush

@section('content')
    @php
        $hero = $lesson['hero'];
        $example = $lesson['example'];
        $faded = $lesson['faded'];
        $own = $lesson['own'];
        $mistake = $lesson['mistake'];
        $exercises = $lesson['exercises'];
        $later = $lesson['later'];
        $strips = $lesson['strips'] ?? [];

        $tabled = array_map(
            fn (array $table): string => json_encode($table['rows']),
            array_values(array_filter([$example['table'] ?? null, $later['table'] ?? null])),
        );
        $needsNumbers = fn (?array $picture): bool => ($picture['scene']['type'] ?? null) === 'bars'
            && ! in_array(json_encode(array_map(fn (array $bar): array => [$bar['name'], (string) $bar['value']], $picture['scene']['bars'])), $tabled, true);

        $parts = [
            'namuna' => __('maths.example'),
            'oxirgi-qadam' => __('maths.faded'),
            'ozingiz' => __('maths.own'),
            'xato' => __('maths.mistake'),
            'mashqlar' => __('maths.exercises'),
            'oyin' => __('maths.play'),
            'keyinroq' => __('maths.later'),
            'oqituvchi' => __('maths.teacher'),
            'ota-ona' => __('maths.parent'),
        ];

        $answers = [
            __('maths.faded') => [['answer' => $faded['answer'], 'reason' => $faded['reason']]],
            __('maths.own') => [['answer' => $own['answer'], 'reason' => $own['reason']]],
            __('maths.exercises') => $exercises['items'],
            __('maths.later') => $later['items'],
        ];

        $updated = \App\Support\DateLocale::format(\Carbon\CarbonImmutable::parse($lesson['updated_at']), 'j-F, Y');
    @endphp

    <div class="maths-page">
        <div class="maths-intro maths-head">
            @if ($preview)
                <p class="maths-draft"><x-menu.icon name="warning" class="h-5 w-5" aria-hidden="true" /><span>{{ __('maths.draft') }}</span></p>
            @endif
            <p class="maths-kicker">
                <span class="maths-nowrap">{{ __('maths.grade', ['number' => $lesson['grades'][0]]) }}</span>
                @isset($lesson['quarter'])
                    · <span class="maths-nowrap">{{ __('maths.quarter', ['number' => $lesson['quarter']]) }}</span>
                @endisset
            </p>
            <h1>{{ $lesson['heading'] }}</h1>
            <div class="maths-lead">
                @foreach ($lesson['answer'] as $paragraph)
                    <p><x-maths.text :value="$paragraph" /></p>
                @endforeach
            </div>
        </div>

        <nav class="maths-toc" aria-labelledby="maths-toc-title">
            <details class="maths-reveal" x-data x-init="const wide = window.matchMedia('(min-width: 1200px)'); $el.open = wide.matches; wide.addEventListener('change', () => $el.open = wide.matches)">
                <summary><span id="maths-toc-title">{{ __('maths.on_page') }}</span><x-menu.icon name="chevron-down" class="h-5 w-5" aria-hidden="true" /></summary>
                <ul>
                    @foreach ($parts as $id => $name)
                        <li><a href="#{{ $id }}">{{ $name }}</a></li>
                    @endforeach
                </ul>
            </details>
        </nav>

        <article class="maths-column">
            <div class="maths-intro maths-hero">
                @isset($hero['heading'])
                    <h2>{{ $hero['heading'] }}</h2>
                @endisset
                <x-maths.picture :picture="$hero['picture']" :pictures="$pictures" :equation="$hero['equation'] ?? []" :caption="$hero['caption']" :first="true" />
                @if ($needsNumbers($hero['picture']))
                    <x-maths.numbers :scene="$hero['picture']['scene']" :name="$hero['heading'] ?? $lesson['heading']" />
                @endif
                @isset($lesson['note'])
                    <p class="maths-note"><x-maths.text :value="$lesson['note']" /></p>
                @endisset
            </div>

            <section id="namuna" class="maths-part">
                <x-maths.scene :strip="$strips['namuna'] ?? null" :pictures="$pictures" :title="$parts['namuna']" />
                <p class="maths-task"><x-maths.text :value="$example['task']" /></p>
                <x-maths.steps :steps="$example['steps']" :pictures="$pictures" />
                <div class="maths-result">
                    <p class="maths-result__label">{{ __('maths.result') }}</p>
                    <p class="maths-result__value"><x-maths.calc :value="$example['result']" /></p>
                </div>
                @isset($example['table'])
                    <x-maths.table :caption="$example['table']['caption'] ?? $parts['namuna']" :head="$example['table']['head']" :rows="$example['table']['rows']" />
                @endisset
            </section>

            <section id="oxirgi-qadam" class="maths-part">
                <x-maths.scene :strip="$strips['oxirgi-qadam'] ?? null" :pictures="$pictures" :title="$parts['oxirgi-qadam']" />
                <p class="maths-task"><x-maths.text :value="$faded['task']" /></p>
                @isset($faded['picture'])
                    <x-maths.picture :picture="$faded['picture']" :pictures="$pictures" />
                    @if ($needsNumbers($faded['picture']))
                        <x-maths.numbers :scene="$faded['picture']['scene']" :name="$parts['oxirgi-qadam']" />
                    @endif
                @endisset
                <x-maths.steps :steps="$faded['steps']" :pictures="$pictures">
                    <li>
                        <p class="maths-blank"><x-maths.text :value="$faded['question']" /></p>
                        <x-maths.reveal :label="__('maths.show_answer')" :name="$parts['oxirgi-qadam']" :answer="$faded['answer']" :text="$faded['reason']" />
                    </li>
                </x-maths.steps>
            </section>

            <section id="ozingiz" class="maths-part">
                <x-maths.scene :strip="$strips['ozingiz'] ?? null" :pictures="$pictures" :title="$parts['ozingiz']" />
                <p class="maths-task"><x-maths.text :value="$own['task']" /></p>
                @isset($own['picture'])
                    <x-maths.picture :picture="$own['picture']" :pictures="$pictures" />
                    @if ($needsNumbers($own['picture']))
                        <x-maths.numbers :scene="$own['picture']['scene']" :name="$parts['ozingiz']" />
                    @endif
                @endisset
                <x-maths.reveal :label="__('maths.hint')" :text="$own['hint']" />
                <x-maths.reveal :label="__('maths.show_answer')" :name="$parts['ozingiz']" :answer="$own['answer']" :text="$own['reason']" />
            </section>

            <section id="xato" class="maths-part">
                <x-maths.scene :strip="$strips['xato'] ?? null" :pictures="$pictures" :title="$parts['xato']" />
                <p class="maths-task"><x-maths.text :value="$mistake['task']" /></p>
                <div class="maths-compare">
                    <div class="maths-verdict maths-verdict--wrong">
                        <p class="maths-verdict__word"><x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" /><span>{{ __('maths.wrong') }}</span></p>
                        <p class="maths-math"><x-maths.calc :value="$mistake['wrong']" /></p>
                    </div>
                    <div class="maths-verdict maths-verdict--right">
                        <p class="maths-verdict__word"><x-menu.icon name="check" class="h-5 w-5" aria-hidden="true" /><span>{{ __('maths.right') }}</span></p>
                        <p class="maths-math"><x-maths.calc :value="$mistake['right']" /></p>
                    </div>
                </div>
                <p><x-maths.text :value="$mistake['why']" /></p>
                @isset($mistake['picture'])
                    <x-maths.picture :picture="$mistake['picture']" :pictures="$pictures" />
                    @if ($needsNumbers($mistake['picture']))
                        <x-maths.numbers :scene="$mistake['picture']['scene']" :name="$parts['xato']" />
                    @endif
                @endisset
                <p class="maths-rule"><x-maths.text :value="$mistake['rule']" /></p>
            </section>

            <section id="mashqlar" class="maths-part">
                <x-maths.scene :strip="$strips['mashqlar'] ?? null" :pictures="$pictures" :title="$parts['mashqlar']" />
                @isset($exercises['intro'])
                    <p><x-maths.text :value="$exercises['intro']" /></p>
                @endisset
                @isset($exercises['picture'])
                    <x-maths.picture :picture="$exercises['picture']" :pictures="$pictures" />
                @endisset
                <p class="maths-try">{{ __('maths.try_first') }}</p>
                <x-maths.tasks :items="$exercises['items']" :section="$parts['mashqlar']" />
                @if (isset($exercises['picture']) && $needsNumbers($exercises['picture']))
                    <x-maths.numbers :scene="$exercises['picture']['scene']" :name="$parts['mashqlar']" />
                @endif
            </section>

            <section id="oyin" class="maths-part maths-game">
                <x-maths.scene :strip="$strips['oyin'] ?? null" :pictures="$pictures" :title="$parts['oyin']" />
                <p>{{ __('maths.play_text') }}</p>
                @foreach ($buttons as $button)
                    <a href="{{ $button['url'] }}" @class(['maths-button', 'maths-button--solid' => $loop->first])>
                        <x-menu.icon name="play" class="h-5 w-5" aria-hidden="true" />
                        <span>{{ $button['label'] }}</span>
                    </a>
                @endforeach
            </section>

            <section id="keyinroq" class="maths-part">
                <x-maths.scene :strip="$strips['keyinroq'] ?? null" :pictures="$pictures" :title="$parts['keyinroq']" />
                <p>{{ __('maths.later_text') }}</p>
                @if (isset($later['table']))
                    <x-maths.table :caption="$later['intro'] ?? $parts['keyinroq']" :hide-caption="! isset($later['intro'])" :head="$later['table']['head']" :rows="$later['table']['rows']" />
                @elseif (isset($later['intro']))
                    <p><x-maths.text :value="$later['intro']" /></p>
                @endif
                <x-maths.tasks :items="$later['items']" :section="$parts['keyinroq']" />
            </section>

            <div class="maths-part maths-adults">
                <section id="oqituvchi">
                    <x-maths.scene :strip="$strips['oqituvchi'] ?? null" :pictures="$pictures" :title="$parts['oqituvchi']" />
                    <ul>
                        @foreach ($lesson['teacher'] as $line)
                            <li><x-maths.text :value="$line" /></li>
                        @endforeach
                    </ul>@if ($deck !== null)

                    <p><a href="{{ $deck->url() }}">{{ __('lessons.page.for_article', ['count' => $deck->slides]) }}</a></p>@endif

                </section>
                <section id="ota-ona">
                    <x-maths.scene :strip="$strips['ota-ona'] ?? null" :pictures="$pictures" :title="$parts['ota-ona']" />
                    <p>{{ __('maths.parent_text') }}</p>
                    <ul>
                        @foreach ($lesson['parent'] as $line)
                            <li><x-maths.text :value="$line" /></li>
                        @endforeach
                    </ul>
                </section>
            </div>

            <footer class="maths-part maths-end">
                @if ($neighbours['previous'] !== null || $neighbours['next'] !== null)
                    <nav class="maths-neighbours">
                        @foreach (['previous' => 'arrow-left', 'next' => 'arrow-right'] as $side => $icon)
                            @if ($neighbours[$side] !== null)
                                <a href="{{ route('maths.topic', ['locale' => 'uz', 'slug' => $neighbours[$side]['slug']]) }}" class="maths-neighbour maths-neighbour--{{ $side }}">
                                    <span class="maths-neighbour__side">
                                        @if ($side === 'previous')
                                            <x-menu.icon :name="$icon" class="h-4 w-4" aria-hidden="true" />
                                        @endif
                                        <span>{{ __('maths.'.$side) }}</span>
                                        @if ($side === 'next')
                                            <x-menu.icon :name="$icon" class="h-4 w-4" aria-hidden="true" />
                                        @endif
                                    </span>
                                    <span class="maths-neighbour__name">{{ $neighbours[$side]['heading'] }}</span>
                                </a>
                            @endif
                        @endforeach
                    </nav>
                @endif
                <p class="maths-signature">{{ __('maths.team') }} · {!! str_replace(e($updated), '<span class="maths-nowrap">'.e($updated).'</span>', e(__('maths.updated', ['date' => $updated]))) !!}</p>
            </footer>

            <section class="maths-answers">
                <h2>{{ __('maths.answers') }}</h2>
                @foreach ($answers as $heading => $items)
                    <h3>{{ $heading }}</h3>
                    <ol>
                        @foreach ($items as $item)
                            <li>
                                <p class="maths-answer"><x-maths.calc :value="$item['answer']" /></p>
                                <p><x-maths.text :value="$item['reason']" /></p>
                            </li>
                        @endforeach
                    </ol>
                @endforeach
            </section>
        </article>
    </div>
@endsection
