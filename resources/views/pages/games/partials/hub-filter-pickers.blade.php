@php
    $ddTrigger = 'flex h-11 w-full items-center justify-between gap-2 rounded-lg border border-gray-200 bg-white px-3 text-left text-sm text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-600 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:disabled:bg-gray-950 dark:disabled:text-gray-400';
    $ddPanel = 'absolute inset-x-0 top-full z-30 mt-1 rounded-lg border border-gray-200 bg-white shadow-theme-xl dark:border-gray-700 dark:bg-gray-900';
    $ddList = 'max-h-64 overflow-y-auto p-1';
    $ddOption = 'flex w-full cursor-pointer items-center gap-2 rounded-md px-3 py-2 text-left text-sm transition hover:bg-gray-50 dark:hover:bg-white/5';
    $ddLabel = 'mb-1 inline-flex items-center gap-1.5 text-xs font-semibold text-gray-600 dark:text-gray-300';
@endphp

@foreach ($fields as $field)
            @php($key = $field['key'])
            <div class="relative min-w-0" x-on:click.outside="close(@js($key))">
                <span :id="uid + '-{{ $key }}-label'" class="{{ $ddLabel }}">
                    <x-menu.icon :name="$field['icon']" class="h-3.5 w-3.5 text-brand-500" aria-hidden="true" />
                    {{ $field['label'] }}
                </span>

                <button
                    type="button"
                    @if ($key !== 'language') role="combobox" @endif
                    class="{{ $ddTrigger }}"
                    :id="uid + '-{{ $key }}-trigger'"
                    aria-haspopup="listbox"
                    :aria-labelledby="uid + '-{{ $key }}-label ' + uid + '-{{ $key }}-trigger'"
                    :aria-controls="uid + '-{{ $key }}-list'"
                    :aria-expanded="open.{{ $key }}.toString()"
                    :aria-activedescendant="open.{{ $key }} && highlight.{{ $key }} >= 0 && @js($key) !== 'language' ? optionId(@js($key), highlight.{{ $key }}) : null"
                    @if ($key === 'subject')
                        :disabled="grade === ''"
                        :aria-describedby="grade === '' ? uid + '-subject-help' : null"
                    @endif
                    x-ref="{{ $key }}Trigger"
                    @click="toggle(@js($key))"
                    @keydown="onTriggerKeydown(@js($key), $event)"
                >
                    <span class="truncate" x-text="{{ $key }}Label()"></span>
                    <x-menu.icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-500" aria-hidden="true" />
                </button>

                @if ($key === 'subject')
                    <span :id="uid + '-subject-help'" class="sr-only">{{ __('games.select_grade_first_help') }}</span>
                @endif

                <div x-show="open.{{ $key }}" x-cloak x-transition.opacity class="{{ $ddPanel }}">
                    @if ($key === 'language')
                        <div class="border-b border-gray-100 p-2 dark:border-gray-800">
                            <div class="flex items-center gap-2 rounded-lg border border-gray-200 px-2.5 dark:border-gray-700">
                                <x-menu.icon name="search" class="h-4 w-4 shrink-0 text-gray-500" aria-hidden="true" />
                                <input
                                    x-ref="languageSearch"
                                    x-model="languageQuery"
                                    type="text"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    :aria-controls="uid + '-language-list'"
                                    :aria-expanded="open.language.toString()"
                                    :aria-activedescendant="highlight.language >= 0 ? optionId('language', highlight.language) : null"
                                    aria-label="{{ __('games.language_search_placeholder') }}"
                                    placeholder="{{ __('games.language_search_placeholder') }}"
                                    class="h-9 w-full bg-transparent text-sm text-gray-800 outline-none placeholder:text-gray-500 dark:text-white/90"
                                    @input="highlight.language = optionsFor('language').length > 0 ? 0 : -1"
                                    @keydown="onListKeydown('language', $event)"
                                >
                            </div>
                        </div>
                    @endif

                    <div role="listbox" :id="uid + '-{{ $key }}-list'" :aria-labelledby="uid + '-{{ $key }}-label'" class="{{ $ddList }}">
                        <template x-for="(option, index) in optionsFor(@js($key))" :key="option.value === '' ? '__all' : option.value">
                            <div
                                role="option"
                                :id="optionId(@js($key), index)"
                                :aria-selected="isSelected(@js($key), option.value).toString()"
                                class="{{ $ddOption }}"
                                :class="{
                                    'bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-200': isSelected(@js($key), option.value),
                                    'text-gray-700 dark:text-gray-200': ! isSelected(@js($key), option.value),
                                    'ring-2 ring-inset ring-brand-500/40': highlight.{{ $key }} === index,
                                }"
                                @mousemove="highlight.{{ $key }} = index"
                                @click="pick(@js($key), option.value)"
                            >
                                <span class="truncate" x-text="option.label"></span>
                            </div>
                        </template>
                    </div>
                    @if ($key === 'language')
                        <div x-show="optionsFor('language').length === 0" role="status" class="px-3 py-6 text-center text-sm text-gray-600 dark:text-gray-400">{{ __('games.language_search_empty') }}</div>
                    @endif
                </div>
            </div>
        @endforeach

