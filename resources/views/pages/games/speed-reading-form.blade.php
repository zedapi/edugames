@extends('layouts.app')

@push('head')
    @vite('resources/js/speed-reading-form.js')
@endpush

@section('content')
    @php
        $hubUrl = route('games.speed-reading.hub', ['locale' => $locale]);
        $titleValue = (string) old('title', $passage?->title ?? '');
        $bodyValue = (string) old('body', $passage?->body ?? '');
        $gradeValue = (string) old('grade_id', $passage?->grade_id ?? '');
        $visibilityValue = (string) old('visibility', $passage?->visibility ?? 'private');
        $languageValue = (string) old('language', $passage?->language ?? app()->getLocale());
        $syllableSplitValue = (bool) old('syllable_split', $passage?->syllable_split ?? false);

        $removeCoverValue = filter_var(old('remove_cover_image'), FILTER_VALIDATE_BOOLEAN);
        $changedMeanwhile = $passage !== null && $errors->has('revision');
        $postedRevision = old('revision');
        $revision = match (true) {
            $changedMeanwhile, old() === [] => $storedRevision ?? '',
            default => is_scalar($postedRevision) ? (string) $postedRevision : '',
        };

        $labelClass = 'mb-1.5 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300';
        $counterClass = 'shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400';
        $inputClass = 'h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $selectClass = $inputClass;
        $areaClass = 'w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3 text-base sm:text-sm leading-7 text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $hintClass = 'mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400';
        $groupClass = 'min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]';
        $secondaryButtonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5';
        $primaryButtonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500 disabled:shadow-none dark:disabled:bg-gray-700 dark:disabled:text-gray-400';
    @endphp

    @include('partials.form-feedback', ['builderErrorSummary' => $changedMeanwhile])

    <div
        class="space-y-6"
        x-data="speedReadingForm({
            generateUrl: @js($generateUrl),
            attemptStatusUrlTemplate: @js($attemptStatusUrlTemplate),
            titleLength: @js(mb_strlen($titleValue)),
            bodyText: @js($bodyValue),
            visibility: @js($visibilityValue),
            language: @js($languageValue),
            messages: {
                waiting: @js(__('speed_reading.generate.waiting')),
                done: @js(__('speed_reading.generate.done')),
                failed: @js(__('speed_reading.errors.save_failed')),
            },
        })"
    >
        <x-games.builder-page-header
            :back-href="$hubUrl"
            :back-label="__('speed_reading.actions.back_to_list')"
            :title="$title"
            :description="$passage ? __('speed_reading.edit_subtitle') : __('speed_reading.create_subtitle')"
            :badge="__('speed_reading.hub_title')"
            badge-icon="book-open"
        />

        <x-games.builder-panel
            :title="__('speed_reading.generate.title')"
            :description="__('speed_reading.generate.description')"
            body-class="space-y-4 p-3 sm:p-5"
        >
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5 lg:grid-cols-[minmax(0,1fr)_12rem_auto] lg:items-end">
                <div>
                    <label class="{{ $labelClass }}" for="generate-topic">
                        <x-menu.icon name="sparkles" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                        {{ __('speed_reading.fields.topic') }}
                    </label>
                    <input id="generate-topic" type="text" class="{{ $inputClass }}" maxlength="200" x-model="topic" x-on:keydown.enter.prevent="generate()" placeholder="{{ __('speed_reading.placeholders.topic') }}">
                </div>

                <div>
                    <label class="{{ $labelClass }}" for="generate-words">
                        <x-menu.icon name="article" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                        {{ __('speed_reading.fields.word_count') }}
                    </label>
                    <input id="generate-words" type="number" min="30" max="300" step="10" class="{{ $inputClass }}" x-model.number="wordCount">
                </div>

                <button type="button" class="{{ $primaryButtonClass }} w-full sm:col-span-2 lg:col-span-1 lg:w-auto" x-bind:disabled="busy || topic.trim() === ''" x-bind:aria-busy="busy ? 'true' : 'false'" x-on:click="generate()">
                    <span x-show="busy" style="display: none" class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span>
                    <x-menu.icon name="sparkles" class="h-4 w-4" x-show="!busy" aria-hidden="true" />
                    {{ __('speed_reading.actions.generate') }}
                </button>
            </div>

            <p
                class="rounded-xl bg-gray-50 px-3 py-2 text-xs leading-5 text-gray-600 dark:bg-white/5 dark:text-gray-300"
                role="status"
                aria-live="polite"
                x-cloak
                x-show="message !== ''"
                x-text="message"
            ></p>
        </x-games.builder-panel>

        <form method="POST" action="{{ $action }}" enctype="multipart/form-data" class="min-w-0 space-y-6" x-on:submit="holdRepeatedSubmit($event)"@if ($passage) autocomplete="off"@endif>
            @csrf
            @if ($passage)
                @method('PUT')
                <input type="hidden" name="revision" value="{{ $revision }}"@if (old() !== []) data-returned="{{ is_scalar($postedRevision) ? $postedRevision : '' }}"@endif autocomplete="off">
            @endif

            @if ($changedMeanwhile)
                @include('partials.builder-changed-notice', [
                    'savedUrl' => route('games.speed-reading.edit', ['locale' => $locale, 'passage' => $passage->public_id]),
                    'saveLabel' => __('speed_reading.actions.save'),
                    'pictureNote' => $errors->first('cover_image'),
                ])
            @endif

            <x-games.builder-panel body-class="space-y-4 p-3 sm:space-y-5 sm:p-5">
                <div class="{{ $groupClass }}">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label class="{{ $labelClass }}" for="passage-title">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                                <span>{{ __('speed_reading.fields.title') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span class="{{ $counterClass }}" x-text="titleLength + '/120'">{{ mb_strlen($titleValue) }}/120</span>
                        </div>
                        <input
                            id="passage-title"
                            name="title"
                            type="text"
                            class="{{ $inputClass }}"
                            maxlength="120"
                            required
                            placeholder="{{ __('speed_reading.placeholders.title') }}"
                            value="{{ $titleValue }}"
                            x-ref="title"
                            x-on:input="titleLength = $event.target.value.length"
                        >
                    </div>

                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label class="{{ $labelClass }}" for="passage-body">
                                <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                                <span>{{ __('speed_reading.fields.body') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span class="{{ $counterClass }}" x-text="wordCountLabel(@js(__('speed_reading.list.word_count', ['count' => ':count'])))">{{ __('speed_reading.list.word_count', ['count' => 0]) }}</span>
                        </div>
                        <textarea
                            id="passage-body"
                            name="body"
                            class="{{ $areaClass }} min-h-[12rem] sm:min-h-[16rem]"
                            rows="10"
                            required
                            placeholder="{{ __('speed_reading.placeholders.body') }}"
                            x-ref="body"
                            x-on:input="bodyText = $event.target.value"
                        >{{ $bodyValue }}</textarea>
                        <p class="{{ $hintClass }}">{{ __('speed_reading.hints.body') }}</p>
                    </div>
                </div>

                <div class="{{ $groupClass }}">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5">
                        <div>
                            <label class="{{ $labelClass }}" for="passage-language">
                                <x-menu.icon name="globe" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                                <span>{{ __('speed_reading.fields.language') }}<span class="text-error-500">*</span></span>
                            </label>
                            <select id="passage-language" name="language" class="{{ $selectClass }}" required x-ref="language" x-model="language">
                                @foreach (\App\Support\ContentLanguages::all() as $entry)
                                    <option value="{{ $entry['code'] }}" @selected($languageValue === $entry['code'])>
                                        {{ $entry['native'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="{{ $labelClass }}" for="passage-grade">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                                {{ __('speed_reading.fields.grade') }}
                            </label>
                            <select id="passage-grade" name="grade_id" class="{{ $selectClass }}" x-ref="grade">
                                <option value="">{{ __('speed_reading.placeholders.grade') }}</option>
                                @foreach ($gradeVocabulary as $gradeOption)
                                    <option value="{{ $gradeOption['id'] }}" @selected($gradeValue === (string) $gradeOption['id'])>
                                        {{ $gradeOption['name'] }}
                                    </option>
                                @endforeach
                            </select>
                            <p class="{{ $hintClass }}">{{ __('speed_reading.hints.grade') }}</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5">
                        <div>
                            <div class="{{ $labelClass }}">
                                <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                                {{ __('speed_reading.fields.visibility') }}
                            </div>
                            <input type="hidden" name="visibility" x-model="visibility">
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    x-on:click="visibility = 'private'"
                                    class="min-h-11 rounded-xl border px-4 py-2.5 text-sm font-medium transition"
                                    :class="visibility === 'private' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'"
                                    :aria-pressed="visibility === 'private' ? 'true' : 'false'"
                                >{{ __('speed_reading.visibility.private') }}</button>
                                <button
                                    type="button"
                                    x-on:click="visibility = 'public'"
                                    class="min-h-11 rounded-xl border px-4 py-2.5 text-sm font-medium transition"
                                    :class="visibility === 'public' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'"
                                    :aria-pressed="visibility === 'public' ? 'true' : 'false'"
                                >{{ __('speed_reading.visibility.public') }}</button>
                            </div>
                            <p class="{{ $hintClass }}">{{ __('speed_reading.hints.visibility') }}</p>

                            <div class="mt-4" x-cloak x-show="language === 'uz'">
                                <input type="hidden" name="syllable_split" value="0">
                                <label class="inline-flex min-h-11 items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300" for="passage-syllable-split">
                                    <input
                                        id="passage-syllable-split"
                                        type="checkbox"
                                        name="syllable_split"
                                        value="1"
                                        class="h-4 w-4 rounded border-gray-300 text-brand-500 focus:ring-brand-500/30 dark:border-gray-600 dark:bg-gray-900"
                                        @checked($syllableSplitValue)
                                    >
                                    <x-menu.icon name="feather" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                                    {{ __('speed_reading.fields.syllable_split') }}
                                </label>
                                <p class="{{ $hintClass }}">{{ __('speed_reading.hints.syllable_split') }}</p>
                            </div>
                        </div>

                        <div>
                            <label class="{{ $labelClass }}" for="passage-cover">
                                <x-menu.icon name="image" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                                {{ __('speed_reading.fields.cover_image') }}
                            </label>
                            {{-- The native control prints the browser's own label, which is not
                                 the page's locale; the file input stays off-screen behind a
                                 button this application writes. --}}
                            <div x-data="{ coverName: '' }">
                                <input
                                    id="passage-cover"
                                    name="cover_image"
                                    type="file"
                                    class="sr-only"
                                    accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}"
                                    x-ref="cover"
                                    x-on:change="coverName = $event.target.files?.[0]?.name ?? ''"
                                >

                                <div class="flex flex-wrap items-center gap-2">
                                    <button
                                        type="button"
                                        class="{{ $secondaryButtonClass }} border-dashed"
                                        x-on:click="$refs.cover.click()"
                                    >
                                        <x-menu.icon name="upload" class="h-4 w-4" aria-hidden="true" />
                                        <span x-text="coverName === '' ? @js(__('games.builder.upload_image')) : @js(__('games.builder.replace_image'))">{{ __('games.builder.upload_image') }}</span>
                                    </button>

                                    <span class="min-w-0 truncate text-xs text-gray-600 dark:text-gray-300" x-cloak x-show="coverName !== ''" x-text="coverName"></span>
                                </div>
                            </div>
                            <p class="{{ $hintClass }}">{{ __('speed_reading.hints.cover_image') }}</p>

                            @if ($passage?->cover_media_id)
                                @if ($coverUrl)
                                    <div class="mt-3 aspect-[16/9] w-40 overflow-hidden rounded-xl border border-gray-200 bg-gray-50 dark:border-gray-700 dark:bg-gray-900">
                                        <img src="{{ $coverUrl }}?v={{ $storedRevision }}" alt="" class="h-full w-full object-cover" loading="lazy">
                                    </div>
                                @endif

                                <label class="mt-2 inline-flex min-h-11 items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
                                    <input type="checkbox" name="remove_cover_image" value="1" class="h-4 w-4 rounded border-gray-300 text-brand-500 focus:ring-brand-500/30 dark:border-gray-600 dark:bg-gray-900" @checked($removeCoverValue)>
                                    {{ __('speed_reading.fields.remove_cover_image') }}
                                </label>
                            @endif
                        </div>
                    </div>
                </div>
            </x-games.builder-panel>

            <x-games.builder-footer>
                <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <div class="inline-flex items-center gap-2 self-start rounded-full bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">
                        <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" aria-hidden="true" />
                        <span x-text="wordCountLabel(@js(__('speed_reading.list.word_count', ['count' => ':count'])))">{{ __('speed_reading.list.word_count', ['count' => 0]) }}</span>
                    </div>

                    <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center">
                        @if ($passage)
                            <button type="button" class="{{ $secondaryButtonClass }} text-error-600 hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10" x-on:click="deleteOpen = true">
                                <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                {{ __('speed_reading.actions.delete') }}
                            </button>
                        @endif

                        <a href="{{ $hubUrl }}" class="{{ $secondaryButtonClass }}">
                            <x-menu.icon name="chevron-left" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.cancel') }}
                        </a>

                        <button type="submit" class="{{ $primaryButtonClass }} sm:min-w-[200px]" x-bind:disabled="submitting" x-bind:aria-busy="submitting ? 'true' : 'false'">
                            <span x-show="submitting" style="display: none" class="inline-flex h-4 w-4 animate-spin rounded-full border-2 border-current border-t-transparent" aria-hidden="true"></span>
                            <x-menu.icon name="check" class="h-4 w-4" x-show="!submitting" aria-hidden="true" />
                            <span x-text="submitting ? @js(__('games.builder.saving')) : @js(__('speed_reading.actions.save'))">{{ __('speed_reading.actions.save') }}</span>
                        </button>
                    </div>
                </div>
            </x-games.builder-footer>
        </form>

        @if ($passage)
            <form method="POST" x-ref="deleteForm" class="hidden"
                  action="{{ route('games.speed-reading.destroy', ['locale' => $locale, 'passage' => $passage->public_id]) }}">
                @csrf
                @method('DELETE')
            </form>

            <x-ui.confirm-modal
                open="deleteOpen"
                cancel="deleteOpen = false"
                :title="__('speed_reading.delete_confirm_title')"
                :description="__('speed_reading.delete_confirm_body')"
                title-id="speed-reading-delete-modal-title"
            >
                <x-slot:actions>
                    <button type="button" class="{{ $secondaryButtonClass }}" data-modal-cancel x-on:click="deleteOpen = false">
                        {{ __('speed_reading.actions.cancel') }}
                    </button>
                    <button type="button" class="{{ $primaryButtonClass }} bg-error-500 hover:bg-error-600" x-on:click="$refs.deleteForm.submit()">
                        {{ __('speed_reading.actions.delete') }}
                    </button>
                </x-slot:actions>
            </x-ui.confirm-modal>
        @endif
    </div>
@endsection
