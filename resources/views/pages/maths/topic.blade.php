@extends('layouts.app')

@push('head')
    <link rel="preload" href="{{ Vite::asset('public/fonts/app-onest/Onest-Medium.woff2') }}" as="font" type="font/woff2" crossorigin>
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

        $heading = 'text-lg font-semibold text-gray-900 dark:text-white/90';

        $updated = \App\Support\DateLocale::format(\Carbon\CarbonImmutable::parse($lesson['updated_at']), 'j-F, Y');
    @endphp

    <div class="dashboard-page maths-page">
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <x-section-page.head
                    kind="maths"
                    :title="$card->title"
                    :description="$card->summary"
                    :back-url="route('maths.index', ['locale' => app()->getLocale()])"
                    :back-label="__('maths.all')"
                    :chips="$card->chips()"
                    :draft="$card->draft ? __('maths.draft') : null"
                    :author="__('maths.team')"
                    :start="['url' => $card->button['url'], 'icon' => 'play-circle', 'label' => $card->playLabel()]"
                    :second="$deck !== null ? ['url' => $deck->url(), 'icon' => 'presentation', 'label' => __('lessons.page.view')] : null"
                />
            </div>

            <div class="dashboard-surface-body maths-body">
                <x-maths.part
                    :pictures="$pictures"
                    :title="$hero['heading'] ?? null"
                    :picture="$hero['picture']"
                    :equation="$hero['equation'] ?? []"
                    :caption="$hero['caption']"
                    :first="true"
                    :numbers="$needsNumbers($hero['picture'])"
                    :name="$hero['heading'] ?? $lesson['heading']"
                >
                    <x-slot:lead>
                        @foreach (array_slice($lesson['answer'], 1) as $paragraph)
                            <p><x-maths.text :value="$paragraph" /></p>
                        @endforeach
                    </x-slot:lead>
                    @isset($lesson['note'])
                        <p class="maths-note"><x-maths.text :value="$lesson['note']" /></p>
                    @endisset
                </x-maths.part>

                <nav class="maths-part maths-contents" aria-label="{{ __('maths.on_page') }}">
                    <details class="maths-reveal" x-data x-init="const wide = window.matchMedia('(min-width: 1200px)'); $el.open = wide.matches; wide.addEventListener('change', () => $el.open = wide.matches)">
                        <x-section-page.outlined tag="summary"><span>{{ __('maths.on_page') }}</span><x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0" aria-hidden="true" /></x-section-page.outlined>
                        <ol class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($parts as $id => $name)
                                <li><x-section-page.link-tile :url="'#'.$id" :number="$loop->iteration" :name="$name" /></li>
                            @endforeach
                        </ol>
                    </details>
                </nav>

                <x-maths.part id="namuna" :pictures="$pictures" :title="$parts['namuna']" :strip="$strips['namuna'] ?? null">
                    <x-slot:lead>
                        <p class="maths-task"><x-maths.text :value="$example['task']" /></p>
                    </x-slot:lead>
                    <x-slot:below>
                        <x-maths.steps :steps="$example['steps']" :pictures="$pictures" />
                        <div class="maths-result">
                            <p>{{ __('maths.result') }}</p>
                            <p class="maths-result__value"><x-maths.calc :value="$example['result']" /></p>
                        </div>
                        @isset($example['table'])
                            <x-maths.table :caption="$example['table']['caption'] ?? $parts['namuna']" :head="$example['table']['head']" :rows="$example['table']['rows']" />
                        @endisset
                    </x-slot:below>
                </x-maths.part>

                <x-maths.part id="oxirgi-qadam" :pictures="$pictures" :title="$parts['oxirgi-qadam']" :picture="$faded['picture'] ?? null" :strip="$strips['oxirgi-qadam'] ?? null" :numbers="$needsNumbers($faded['picture'] ?? null)">
                    <x-slot:lead>
                        <p class="maths-task"><x-maths.text :value="$faded['task']" /></p>
                    </x-slot:lead>
                    <x-maths.steps :steps="$faded['steps']" :pictures="$pictures">
                        <li>
                            <p class="maths-blank"><x-maths.text :value="$faded['question']" /></p>
                            <x-maths.reveal :label="__('maths.show_answer')" :name="$parts['oxirgi-qadam']" :answer="$faded['answer']" :text="$faded['reason']" />
                        </li>
                    </x-maths.steps>
                </x-maths.part>

                <x-maths.part id="ozingiz" :pictures="$pictures" :title="$parts['ozingiz']" :picture="$own['picture'] ?? null" :strip="$strips['ozingiz'] ?? null" :numbers="$needsNumbers($own['picture'] ?? null)">
                    <x-slot:lead>
                        <p class="maths-task"><x-maths.text :value="$own['task']" /></p>
                    </x-slot:lead>
                    <x-maths.reveal :label="__('maths.hint')" :text="$own['hint']" />
                    <x-maths.reveal :label="__('maths.show_answer')" :name="$parts['ozingiz']" :answer="$own['answer']" :text="$own['reason']" />
                </x-maths.part>

                <x-maths.part id="xato" :pictures="$pictures" :title="$parts['xato']" :picture="$mistake['picture'] ?? null" :strip="$strips['xato'] ?? null" :numbers="$needsNumbers($mistake['picture'] ?? null)">
                    <x-slot:lead>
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
                    </x-slot:lead>
                    <p class="maths-strong"><x-maths.text :value="$mistake['rule']" /></p>
                </x-maths.part>

                <x-maths.part id="mashqlar" :pictures="$pictures" :title="$parts['mashqlar']" :picture="$exercises['picture'] ?? null" :strip="$strips['mashqlar'] ?? null">
                    @isset($exercises['intro'])
                        <x-slot:lead>
                            <p><x-maths.text :value="$exercises['intro']" /></p>
                        </x-slot:lead>
                    @endisset
                    <p class="maths-strong">{{ __('maths.try_first') }}</p>
                    <x-slot:tasks>
                        <x-maths.tasks :items="$exercises['items']" :section="$parts['mashqlar']" />
                    </x-slot:tasks>
                    <x-slot:below>
                        @if (isset($exercises['picture']) && $needsNumbers($exercises['picture']))
                            <x-maths.numbers :scene="$exercises['picture']['scene']" :name="$parts['mashqlar']" />
                        @endif
                    </x-slot:below>
                </x-maths.part>

                <x-maths.part id="oyin" class="maths-game" :pictures="$pictures" :title="$parts['oyin']" :strip="$strips['oyin'] ?? null">
                    <p>{{ __('maths.play_text') }}</p>
                    @foreach ($buttons as $button)
                        <x-section-page.outlined :href="$button['url']"><x-menu.icon name="play-circle" class="h-4 w-4 shrink-0" aria-hidden="true" /><span>{{ $button['label'] }}</span></x-section-page.outlined>
                    @endforeach
                </x-maths.part>

                <x-maths.part id="keyinroq" :pictures="$pictures" :title="$parts['keyinroq']" :strip="$strips['keyinroq'] ?? null">
                    <p>{{ __('maths.later_text') }}</p>
                    <x-slot:below>
                        @if (isset($later['table']))
                            <x-maths.table :caption="$later['intro'] ?? $parts['keyinroq']" :hide-caption="! isset($later['intro'])" :head="$later['table']['head']" :rows="$later['table']['rows']" />
                        @elseif (isset($later['intro']))
                            <p><x-maths.text :value="$later['intro']" /></p>
                        @endif
                        <x-maths.tasks :items="$later['items']" :section="$parts['keyinroq']" />
                    </x-slot:below>
                </x-maths.part>

                <div class="maths-part maths-adults">
                    <x-maths.part id="oqituvchi" :pictures="$pictures" :title="$parts['oqituvchi']" :strip="$strips['oqituvchi'] ?? null">
                        <ul>
                            @foreach ($lesson['teacher'] as $line)
                                <li><x-maths.text :value="$line" /></li>
                            @endforeach
                        </ul>
                    </x-maths.part>
                    <x-maths.part id="ota-ona" :pictures="$pictures" :title="$parts['ota-ona']" :strip="$strips['ota-ona'] ?? null">
                        <p>{{ __('maths.parent_text') }}</p>
                        <ul>
                            @foreach ($lesson['parent'] as $line)
                                <li><x-maths.text :value="$line" /></li>
                            @endforeach
                        </ul>
                    </x-maths.part>
                </div>

                @if ($deck !== null || $neighbours !== [])
                    <section class="maths-part maths-more" aria-labelledby="maths-more">
                        <h2 id="maths-more" class="{{ $heading }}">{{ __('lessons.page.more') }}</h2>
                        @if ($deck !== null)
                            <ul class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <li><x-section-page.link-tile :url="$deck->url()" icon="presentation" :name="__('lessons.page.all_slides')" :text="__('lessons.page.slides', ['count' => $deck->slides])" /></li>
                            </ul>
                        @endif
                        @if ($neighbours !== [])
                            <div class="mt-3 grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                                @foreach ($neighbours as $side => $neighbour)
                                    <div class="flex flex-col gap-2">
                                        <p class="text-sm font-medium text-gray-600 dark:text-gray-300">{{ __('maths.'.$side) }}</p>
                                        <x-maths.card :card="$neighbour" heading="h3" />
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </section>
                @endif

                <p class="maths-part maths-signature">{{ __('maths.team') }} · {!! str_replace(e($updated), '<span class="maths-nowrap">'.e($updated).'</span>', e(__('maths.updated', ['date' => $updated]))) !!}</p>

                <section class="maths-answers">
                    <h2 class="{{ $heading }}">{{ __('maths.answers') }}</h2>
                    @foreach ($answers as $part => $items)
                        <h3>{{ $part }}</h3>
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
            </div>
        </section>
    </div>
@endsection
