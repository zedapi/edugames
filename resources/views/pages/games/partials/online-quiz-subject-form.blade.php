@push('head')
    @include('partials.mathjax-head')
    @include('partials.formula-editor-boot')
    @vite('resources/js/games-formula.js')
@endpush

@php
    use App\Services\Games\GameContentService;
    use App\Support\Localization;

    $subject = $subject ?? null;
    $isEdit = $subject !== null;
    $scalarText = static fn ($value): string => is_scalar($value) ? trim((string) $value) : '';
    $scalarString = static fn ($value): string => is_scalar($value) ? (string) $value : '';
    $currentLocale = Localization::normalize($scalarString(old('language', $subject?->language ?? app()->getLocale()))) ?? app()->getLocale();
    $contentLanguages = \App\Support\ContentLanguages::all();
    $quickLanguages = \App\Support\ContentLanguages::quick();
    $quickLanguageCodes = \App\Support\ContentLanguages::quickCodes();
    // Media identifiers are uuid strings; never coerce them to int. The legacy `*_id` keys are
    // only read as a deprecated fallback for input replayed from a pre-migration payload.
    $mediaRef = static fn ($uuid, $legacy = null): string => $scalarText($uuid) !== ''
        ? $scalarText($uuid)
        : $scalarText($legacy);
    $oldCoverMediaId = $mediaRef(old('cover_media_uuid'), old('cover_media_id'));
    $selectedGradeIds = collect(old('grade_ids', $subject?->selectedGradeIds() ?? (old('grade_id') ? [old('grade_id')] : [])))
        ->map($scalarText)
        ->filter()
        ->unique()
        ->values()
        ->all();
    $selectedSubjectId = old('subject_id', $subject?->selectedSubjectId() ?? '');
    $changedMeanwhile = $isEdit && $errors->has('revision');
    $revision = $changedMeanwhile || old() === [] ? $storedRevision : $scalarString(old('revision'));
    $existingCoverMediaId = $isEdit
        ? $mediaRef($subject->coverMedia?->uuid)
        : $mediaRef(old('existing_cover_media_uuid'), old('existing_cover_media_id'));
    $existingCoverPreviewUrl = old('cover_preview_url', $subject?->cover_url ?? '');
    $storedQuestionImages = collect($subject?->questions)->mapWithKeys(fn (\App\Models\OnlineQuizQuestion $question): array => [
        (int) $question->getKey() => [
            'uuid' => (string) ($question->imageMedia?->uuid ?? ''),
            'url' => (string) ($question->image_url ?? ''),
            'name' => (string) ($question->imageMedia?->original_name ?? ''),
        ],
    ])->all();
    $initialQuestions = collect(old(
        'questions',
        $subject?->questions
            ? $subject->questions
                ->values()
                ->map(fn (\App\Models\OnlineQuizQuestion $question): array => [
                    'question_id' => (int) $question->getKey(),
                    'question_text' => (string) $question->question_text,
                    'option_a' => (string) $question->option_a,
                    'option_b' => (string) $question->option_b,
                    'option_c' => (string) $question->option_c,
                    'option_d' => (string) $question->option_d,
                    'correct_option' => (int) $question->correct_option,
                    'time_limit_sec' => (int) $question->time_limit_sec,
                    'points' => (int) $question->points,
                ])
                ->all()
            : []
    ))
        ->values()
        ->map(function ($row, int $index) use ($defaultQuestionTimeLimit, $defaultQuestionPoints, $mediaRef, $scalarText, $scalarString, $errors, $savedQuestionImages, $storedQuestionImages, $isEdit): array {
            $question = is_array($row) ? $row : [];
            $imageGone = $errors->has('questions.'.$index.'.image');
            $existingMediaUuid = $imageGone ? '' : $mediaRef($question['existing_media_uuid'] ?? null, $question['existing_media_id'] ?? null);
            $tempImageUuid = $imageGone ? '' : $mediaRef($question['temp_image_uuid'] ?? null, $question['temp_image_id'] ?? null);
            $savedImage = $savedQuestionImages[$existingMediaUuid] ?? null;

            if ($isEdit && ! $imageGone) {
                $savedImage = $storedQuestionImages[(int) $scalarText($question['question_id'] ?? null)] ?? $savedImage;
                $existingMediaUuid = $savedImage ? ($savedImage['uuid'] ?? $existingMediaUuid) : '';
            }

            if ($isEdit && $tempImageUuid === '') {
                $question['image_preview_url'] = $savedImage['url'] ?? '';
                $question['image_name'] = $savedImage['name'] ?? '';
            }

            return [
                'question_id' => isset($question['question_id']) && (int) $question['question_id'] > 0 ? (int) $question['question_id'] : null,
                'existing_media_uuid' => $existingMediaUuid,
                'temp_image_uuid' => $tempImageUuid,
                'remove_image' => filter_var($question['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'imagePreviewUrl' => $imageGone ? '' : $scalarString($question['image_preview_url'] ?? $question['imagePreviewUrl'] ?? ''),
                'imageName' => $imageGone ? '' : $scalarString($question['image_name'] ?? $question['imageName'] ?? ''),
                'existing_image_preview_url' => (string) ($savedImage['url'] ?? ''),
                'existing_image_name' => (string) ($savedImage['name'] ?? ''),
                'question_text' => $scalarText($question['question_text'] ?? ''),
                'option_a' => $scalarText($question['option_a'] ?? ''),
                'option_b' => $scalarText($question['option_b'] ?? ''),
                'option_c' => $scalarText($question['option_c'] ?? ''),
                'option_d' => $scalarText($question['option_d'] ?? ''),
                'correct_option' => $question['correct_option'] ?? null,
                'time_limit_sec' => array_key_exists('time_limit_sec', $question) ? $question['time_limit_sec'] : (int) $defaultQuestionTimeLimit,
                'points' => array_key_exists('points', $question) ? $question['points'] : (int) $defaultQuestionPoints,
            ];
        })
        ->values()
        ->all();

    if ($initialQuestions === []) {
        $initialQuestions[] = [
            'question_id' => null,
            'existing_media_uuid' => '',
            'temp_image_uuid' => '',
            'remove_image' => false,
            'imagePreviewUrl' => '',
            'imageName' => '',
            'existing_image_preview_url' => '',
            'existing_image_name' => '',
            'question_text' => '',
            'option_a' => '',
            'option_b' => '',
            'option_c' => '',
            'option_d' => '',
            'correct_option' => null,
            'time_limit_sec' => (int) $defaultQuestionTimeLimit,
            'points' => (int) $defaultQuestionPoints,
        ];
    }

    $questionValidationErrors = collect($errors->getMessages())
        ->filter(fn ($messages, $key): bool => $key === 'questions' || str_starts_with((string) $key, 'questions.'))
        ->all();

    $initialQuestionCount = count(array_filter($initialQuestions, \App\Models\OnlineQuizQuestion::isPlayableRow(...)));
    $errorOrder = \App\Support\BuilderErrorOrder::onlineQuiz(count($initialQuestions));
    $isReadyToPlay = $initialQuestionCount >= (int) $minimumQuestions;
    $initialRowCount = count($initialQuestions);
    $initialMissing = max(0, (int) $minimumQuestions - $initialQuestionCount);
    $initialReadinessHint = match (true) {
        $isReadyToPlay => __('online-quiz.manage.ready'),
        $initialRowCount >= (int) $minimumQuestions => trans_choice('online-quiz.manage.complete_more_questions', $initialMissing, ['count' => $initialMissing]),
        default => trans_choice('online-quiz.manage.need_more_questions', $initialMissing, ['count' => $initialMissing]),
    };
    $initialIncompleteNumbers = array_map(
        static fn (int $index): int => $index + 1,
        array_keys(array_filter($initialQuestions, static fn (array $question): bool => ! \App\Models\OnlineQuizQuestion::isPlayableRow($question))),
    );
    $showIncompleteQuestions = $initialIncompleteNumbers !== []
        && ($initialRowCount >= (int) $maximumQuestions || ($initialRowCount >= (int) $minimumQuestions && ! $isReadyToPlay));
    $initialIncompleteList = implode(', ', array_slice($initialIncompleteNumbers, 0, 5)).(count($initialIncompleteNumbers) > 5 ? ', …' : '');
@endphp

<div
    x-data="onlineQuizSubjectForm({
        subjects: @js($subjectOptions),
        coverUploadUrl: @js($coverUploadUrl),
        questionImageUploadUrl: @js($questionImageUploadUrl),
        tempMediaDeleteUrlTemplate: @js(route('games.temp-media.destroy', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false)),
        mediaStateUrlTemplate: @js(route('games.temp-media.state', ['locale' => app()->getLocale(), 'mediaAsset' => '__MEDIA__'], false)),
        imageMaxKb: @js((int) config('games.questions.image_max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB)),
        coverMaxKb: @js((int) config('games.cover.max_kb', \App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB)),
        locale: @js(app()->getLocale()),
        minQuestions: @js((int) $minimumQuestions),
        maxQuestions: @js((int) $maximumQuestions),
        defaults: {
            timeLimit: @js((int) $defaultQuestionTimeLimit),
            points: @js((int) $defaultQuestionPoints),
        },
        validationErrors: @js($questionValidationErrors),
        serverErrors: @js($errors->getMessages()),
        initial: {
            name: @js(old('name', $subject?->name ?? '')),
            description: @js(old('description', $subject?->description ?? '')),
            language: @js($currentLocale),
            grade_id: @js(old('grade_id', $subject?->grade_id ? (string) $subject->grade_id : '')),
            grade_ids: @js($selectedGradeIds),
            subject_id: @js($selectedSubjectId),
            visibility: @js(old('visibility', $subject?->visibility ?? GameContentService::VISIBILITY_PRIVATE)),
            coverPreviewUrl: @js($oldCoverMediaId !== '' ? route('games.cover-temp-image', ['locale' => app()->getLocale(), 'mediaAsset' => $oldCoverMediaId], false) : $existingCoverPreviewUrl),
            coverMediaId: @js($oldCoverMediaId),
            existingCoverMediaId: @js($existingCoverMediaId),
            existingCoverPreviewUrl: @js($existingCoverPreviewUrl),
            coverIsTemporary: @js($oldCoverMediaId !== ''),
            hasExistingCover: @js((bool) $subject?->cover_media_id),
            removeCover: @js((bool) old('remove_cover_image')),
            questions: @js($initialQuestions),
        },
@if ($imageReuseEnabled ?? false)
        imageReuse: {
            enabled: true,
            applied: @js(__('games.builder.reuse_image_applied', ['count' => ':count'])),
        },
@endif
        labels: {
            coverSelected: @js(__('games.cover_selected')),
            imageSelected: @js(__('games.builder.image_selected')),
            imageUploading: @js(__('games.builder.image_uploading')),
            imageUploadFailed: @js(__('uploads.image_upload_failed')),
            imageProcessing: @js(__('uploads.image_processing')),
            imageTooLarge: @js(__('uploads.image_too_large', ['max' => ':max'])),
            imageInvalidType: @js(__('uploads.image_invalid_type')),
            titleRequired: @js(__('games.validation.title_required')),
            titleMin: @js(__('games.validation.title_min')),
            titleMax: @js(__('games.validation.title_max', ['max' => 180])),
            descriptionMax: @js(__('games.validation.description_max', ['max' => 500])),
            promptMax: @js(__('games.validation.prompt_max', ['max' => 1000])),
            optionMax: @js(__('games.validation.option_max', ['max' => 255])),
            subjectGrade: @js(__('games.validation.subject_grade')),
            languageRequired: @js(__('games.validation.language_required')),
            gradeRequired: @js(__('games.validation.grade_required')),
            subjectRequired: @js(__('games.validation.subject_required')),
            promptRequired: @js(__('games.validation.prompt_required')),
            correctOptionRequired: @js(__('games.validation.correct_option')),
            addQuestion: @js(__('games.builder.add_question')),
            questionLabel: @js(__('games.builder.question')),
            count: @js(__('games.builder.count')),
            maxReached: @js(__('games.builder.max_reached')),
            limitReached: @js(__('games.errors.question_limit_reached', ['max' => (int) $maximumQuestions])),
            optionPlaceholder: @js(__('games.builder.option_placeholder', ['letter' => ':letter'])),
            optionOptionalPlaceholder: @js(__('games.builder.option_optional_placeholder', ['letter' => ':letter'])),
            optionRequired: @js(__('validation.required', ['attribute' => ':attribute'])),
            timeRange: @js(__('validation.between.numeric', ['attribute' => __('online-quiz.manage.time_limit'), 'min' => 5, 'max' => 120])),
            timeInteger: @js(__('validation.integer', ['attribute' => __('online-quiz.manage.time_limit')])),
            pointsRange: @js(__('validation.between.numeric', ['attribute' => __('online-quiz.manage.points'), 'min' => 100, 'max' => 5000])),
            pointsInteger: @js(__('validation.integer', ['attribute' => __('online-quiz.manage.points')])),
            ready: @js(__('online-quiz.manage.ready')),
            notReady: @js(__('online-quiz.manage.not_ready')),
            minimumQuestions: @js(__('online-quiz.manage.minimum_questions', ['count' => ':count'])),
            questions: @js(__('online-quiz.manage.questions')),
            needMoreQuestions: @js(__('online-quiz.manage.need_more_questions')),
            completeMoreQuestions: @js(__('online-quiz.manage.complete_more_questions')),
            incompleteQuestions: @js(__('online-quiz.manage.incomplete_questions')),
            goToIncompleteQuestion: @js(__('online-quiz.manage.go_to_incomplete_question')),
            secondsSuffix: @js(__('online-quiz.manage.seconds_suffix')),
            pointsSuffix: @js(__('online-quiz.manage.points_suffix')),
        },
    })"
    class="space-y-6"
>
    <form method="POST" action="{{ $action }}"@if ($isEdit) autocomplete="off"@endif novalidate @submit="prepareForSubmit($event)" @keydown.enter="guardImplicitSubmit($event)" class="space-y-6" data-consent-yield>
        @csrf
        @if ($isEdit)
            @method('PUT')
            <input type="hidden" name="revision" value="{{ $revision }}"@if (old() !== []) data-returned="{{ $scalarString(old('revision')) }}"@endif autocomplete="off">
        @endif

        <input type="hidden" :name="coverMediaField()" :value="coverMediaValue()">
        <input type="hidden" :name="existingCoverMediaField()" :value="existingCoverMediaValue()">
        <input type="hidden" name="remove_cover_image" :value="removeCover ? 1 : 0">
        <input type="hidden" name="grade_id" :value="primaryGradeId()">
        <template x-for="gradeId in selectedGradeIds()" :key="`online-quiz-grade-${gradeId}`">
            <input type="hidden" name="grade_ids[]" :value="gradeId">
        </template>
        <input type="hidden" name="visibility" x-model="form.visibility">

        @if ($changedMeanwhile)
            @include('partials.builder-changed-notice', [
                'savedUrl' => route('games.online-quiz.subjects.edit', ['locale' => app()->getLocale(), 'subject' => $subject]),
                'saveLabel' => __('games.update_set'),
            ])
        @else
            @include('partials.builder-error-summary')
        @endif

        @php $publicMin = \App\Services\Games\GameContentService::PUBLIC_MIN_ITEMS; @endphp
        <x-games.builder-panel body-class="space-y-4 p-3 sm:space-y-5 sm:p-5">
            <x-slot:actions>
                <div class="flex flex-wrap gap-2">
                    <span class="inline-flex items-center gap-2 rounded-full bg-brand-50 px-3 py-1.5 text-xs font-semibold text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-300 dark:ring-brand-500/20">
                        <x-menu.icon name="article" class="h-3.5 w-3.5" />
                        <span x-text="questionsCountLabel()">{{ trans_choice('online-quiz.manage.questions', $initialQuestionCount, ['count' => $initialQuestionCount]) }}</span>
                    </span>
                    <span class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-xs font-semibold ring-1 {{ $isReadyToPlay ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20' }}" :class="isReadyForLive() ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20'">
                        <x-menu.icon name="shield-check" class="h-3.5 w-3.5" />
                        <span x-text="readinessLabel()">{{ $isReadyToPlay ? __('online-quiz.manage.ready') : __('online-quiz.manage.not_ready') }}</span>
                    </span>
                </div>
            </x-slot:actions>

            <div class="grid grid-cols-1 gap-4 sm:gap-5 xl:grid-cols-[minmax(0,1.15fr)_minmax(320px,0.85fr)]">
                <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="builder-anchor" data-builder-field="name" :data-invalid="isMarked('name') ? 'true' : null">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="onlineQuizSubjectName" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('online-quiz.manage.subject_name') }}<span class="text-error-500">*</span></span>
                            </label>
                            <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(form.name || '').length + '/180'"></span>
                        </div>
                        <input id="onlineQuizSubjectName" type="text" name="name" x-model="form.name" @blur="markFieldTouched('name')" maxlength="180" required :aria-invalid="isMarked('name') ? 'true' : null" :aria-describedby="isMarked('name') ? 'builderNameError builderNameServerError' : null" class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-gray-500" placeholder="{{ __('online-quiz.manage.subject_name_placeholder') }}">
                        <p id="builderNameError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="titleError()" x-text="titleError()" x-cloak></p>
                        @error('name')
                            <p :id="showsServerError('name', titleError()) ? 'builderNameServerError' : null" x-show="showsServerError('name', titleError())" class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="builder-anchor" data-builder-field="description" :data-invalid="isMarked('description') ? 'true' : null">
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label for="onlineQuizSubjectDescription" data-builder-label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                                <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                                {{ __('online-quiz.manage.subject_description') }}
                            </label>
                            <span class="shrink-0 text-xs tabular-nums text-gray-500 dark:text-gray-400" x-text="(form.description || '').length + '/500'"></span>
                        </div>
                        <textarea id="onlineQuizSubjectDescription" name="description" x-model="form.description" rows="4" maxlength="500" :aria-invalid="isMarked('description') ? 'true' : null" :aria-describedby="isMarked('description') ? 'builderDescriptionError builderDescriptionServerError' : null" class="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-gray-500" placeholder="{{ __('online-quiz.manage.subject_description_placeholder') }}"></textarea>
                        <p id="builderDescriptionError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="descriptionError()" x-text="descriptionError()" x-cloak></p>
                        @error('description')
                            <p :id="showsServerError('description', descriptionError()) ? 'builderDescriptionServerError' : null" x-show="showsServerError('description', descriptionError())" class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="min-w-0 space-y-4 rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:space-y-5 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                    <div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="builderGradeLabel" :data-invalid="isMarked('grade') ? 'true' : null" :aria-describedby="isMarked('grade') ? 'builderGradeError builderGradeServerError' : null">
                        <div id="builderGradeLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.grade') }}<span class="text-error-500">*</span></span>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($gradeOptions as $grade)
                                <button type="button" @click="toggleGrade(String(@js($grade['id'])))" class="h-10 min-w-10 rounded-xl border px-3 text-sm font-medium transition" :class="gradeSelected(String(@js($grade['id']))) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                    {{ $grade['number'] }}
                                </button>
                            @endforeach
                        </div>
                        <p id="builderGradeError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="gradeError()" x-text="gradeError()" x-cloak></p>
                        @if ($errors->has('grade_ids') || $errors->has('grade_id'))
                            <div :id="showsServerError('grade', gradeError()) ? 'builderGradeServerError' : null" x-show="showsServerError('grade', gradeError())">
                                @error('grade_ids')
                                    <p class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                                @enderror
                                @error('grade_id')
                                    <p class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif
                    </div>

                    <div class="builder-anchor" data-builder-field="cover" tabindex="-1" :data-invalid="isMarked('cover') ? 'true' : null">
                        <div data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="upload" class="h-4 w-4 text-brand-500" />
                            {{ __('games.fields.cover_image') }}
                        </div>

                        <input id="cover_image" x-ref="coverInput" type="file" accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="hidden" :disabled="coverUploading" @change="uploadCoverImage($event)">

                        <button
                            type="button"
                            x-show="!hasCoverImage()"
                            @click="$refs.coverInput.click()"
                            :disabled="coverUploading"
                            class="flex h-12 w-full items-center justify-center gap-2 rounded-xl border border-dashed border-gray-300 bg-white/60 px-4 text-sm font-medium text-gray-500 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 disabled:cursor-not-allowed disabled:opacity-60 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-400 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300"
                        >
                            <x-menu.icon name="upload" class="h-4 w-4" aria-hidden="true" />
                            <span x-text="coverUploading ? labels.imageUploading : @js(__('games.builder.upload_image'))">{{ __('games.builder.upload_image') }}</span>
                        </button>

                        <div x-show="hasCoverImage()" x-cloak class="flex items-center gap-2 rounded-xl border border-gray-200 bg-white p-2 dark:border-gray-700 dark:bg-white/[0.04]">
                            <img :src="coverPreviewUrl" :alt="coverStatusLabel()" class="h-11 w-16 shrink-0 rounded-lg object-cover" x-show="coverPreviewUrl">
                            <span class="min-w-0 flex-1 truncate text-sm text-gray-700 dark:text-gray-200" x-text="coverStatusLabel()"></span>
                            <button type="button" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 text-gray-600 transition hover:border-brand-300 hover:bg-brand-50 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/10 dark:hover:text-brand-300" :aria-label="@js(__('games.builder.preview_image'))" :title="@js(__('games.builder.preview_image'))" @click.prevent="window.open(coverPreviewUrl, '_blank')" x-show="coverPreviewUrl">
                                <x-menu.icon name="eye" class="h-5 w-5" />
                            </button>
                            <button type="button" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10" :aria-label="@js(__('games.clear_cover'))" :title="@js(__('games.clear_cover'))" @click.prevent="clearCoverImage()">
                                <x-menu.icon name="trash-can" class="h-5 w-5" />
                            </button>
                        </div>

                        <p class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="coverError" x-text="coverError" x-cloak></p>
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400" role="status" x-show="coverProcessing" x-text="labels.imageProcessing" x-cloak></p>
                        @error('cover_image')
                            <p :id="showsServerError('cover', coverError) ? 'builderCoverServerError' : null" x-show="showsServerError('cover', coverError)" class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

            <div class="rounded-2xl border border-gray-100 bg-gray-50/70 p-3 sm:p-4 dark:border-gray-800 dark:bg-white/[0.02]">
                <div class="grid grid-cols-1 gap-4 sm:gap-5 md:grid-cols-2 xl:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,1fr)]">
                    <div
                        class="builder-anchor min-w-0"
                        data-builder-field="language"
                        role="group"
                        aria-labelledby="builderLanguageLabel"
                        :data-invalid="isMarked('language') ? 'true' : null"
                        :aria-describedby="isMarked('language') ? 'builderLanguageError builderLanguageServerError' : null"
                        x-data="{
                            languages: @js($contentLanguages),
                            quickCodes: @js($quickLanguageCodes),
                            selectedLanguage() {
                                return this.languages.find((language) => language.code === this.form.language) || null;
                            },
                            isQuick(code) {
                                return this.quickCodes.includes(code);
                            },
                            dropdownLabel() {
                                const selected = this.selectedLanguage();

                                return selected && ! this.isQuick(selected.code)
                                    ? selected.native
                                    : @js(__('games.language_other'));
                            },
                        }"
                    >
                        <div id="builderLanguageLabel" data-builder-label class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="sparkles" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.language') }}<span class="text-error-500">*</span></span>
                        </div>
                        <input type="hidden" name="language" x-model="form.language">
                        <div class="grid grid-cols-5 gap-1.5">
                            @foreach ($quickLanguages as $language)
                                <button type="button" @click="markFieldTouched('language'); form.language = @js($language['code'])" title="{{ $language['english'] }}" class="h-10 min-w-0 rounded-xl border px-1 text-xs font-medium transition sm:text-sm" :class="form.language === @js($language['code']) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                    <span class="block truncate">{{ $language['native'] }}</span>
                                </button>
                            @endforeach
                        </div>
                        <div class="mt-2">
                            <x-games.searchable-select
                                options="languages"
                                option-key="option.code"
                                option-value="option.code"
                                option-label="option.native"
                                option-search="option.native + ' ' + option.english + ' ' + option.code"
                                selected="form.language"
                                on-select="markFieldTouched('language'); form.language = option.code"
                                trigger-label="dropdownLabel()"
                                trigger-class="selectedLanguage() && ! isQuick(selectedLanguage().code) ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : ''"
                                icon="sparkles"
                                :search-placeholder="__('games.language_search_placeholder')"
                                :empty-text="__('games.language_search_empty')"
                            />
                        </div>
                        <p id="builderLanguageError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="languageError()" x-text="languageError()" x-cloak></p>
                        @error('language')
                            <p :id="showsServerError('language', languageError()) ? 'builderLanguageServerError' : null" x-show="showsServerError('language', languageError())" class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="builder-anchor min-w-0" data-builder-field="subject" :data-invalid="isMarked('subject') ? 'true' : null">
                        <label for="subject_id" data-builder-label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="book-open" class="h-4 w-4 text-brand-500" />
                            <span>{{ __('games.fields.subject') }}<span class="text-error-500">*</span></span>
                        </label>
                        <input type="hidden" name="subject_id" x-model="form.subject_id">
                        <div
                            x-data="{
                                subjectTriggerLabel() {
                                    const selected = this.availableSubjects().find((s) => String(s.id) === String(this.form.subject_id));

                                    if (selected) {
                                        return selected.name;
                                    }

                                    return this.selectedGradeIds().length
                                        ? @js(__('games.select_subject'))
                                        : @js(__('games.select_grade_first'));
                                },
                            }"
                        >
                            <x-games.searchable-select
                                options="availableSubjects()"
                                option-key="option.id"
                                option-value="option.id"
                                option-label="option.name"
                                selected="form.subject_id"
                                on-select="form.subject_id = option.id; markFieldTouched('subject')"
                                trigger-label="subjectTriggerLabel()"
                                disabled="selectedGradeIds().length === 0"
                                icon="book-open"
                                trigger-id="subject_id"
                                invalid="isMarked('subject')"
                                error-id="builderSubjectError builderSubjectServerError"
                            />
                        </div>
                        <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="selectedGradeIds().length > 0 && realAvailableSubjects().length === 0" x-cloak>{{ __('games.no_subjects_for_grade') }}</p>
                        <p id="builderSubjectError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="subjectError()" x-text="subjectError()" x-cloak></p>
                        @error('subject_id')
                            <p :id="showsServerError('subject', subjectError()) ? 'builderSubjectServerError' : null" x-show="showsServerError('subject', subjectError())" class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="builder-anchor" data-builder-field="visibility" x-effect="if (questions.length < {{ $publicMin }} && form.visibility === 'public') form.visibility = 'private'">
                        <div class="mb-2 inline-flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
                            <x-menu.icon name="shield-check" class="h-4 w-4 text-brand-500" />
                            {{ __('games.fields.visibility') }}
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" @click="form.visibility = 'public'" :disabled="questions.length < {{ $publicMin }}" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50" :class="form.visibility === 'public' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                {{ __('games.public_label') }}
                            </button>
                            <button type="button" @click="form.visibility = 'private'" class="rounded-xl border px-4 py-2.5 text-sm font-medium transition" :class="form.visibility === 'private' ? 'border-brand-400 bg-brand-50 text-brand-600 ring-3 ring-brand-500/10 dark:bg-brand-500/10 dark:text-brand-300' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5'">
                                {{ __('games.private_label') }}
                            </button>
                        </div>
                        <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400" x-show="questions.length >= {{ $publicMin }}">{{ __('games.visibility_hint') }}</p>
                        <p class="mt-2 text-xs leading-5 text-amber-600 dark:text-amber-400" x-show="questions.length < {{ $publicMin }}" x-cloak>{{ __('games.public_requires_min', ['min' => $publicMin]) }}</p>
                        @error('visibility')
                            <p :id="showsServerError('visibility') ? 'builderVisibilityServerError' : null" x-show="showsServerError('visibility')" class="mt-2 text-xs text-error-600 dark:text-error-300">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

        </x-games.builder-panel>

        <x-games.builder-panel
            body-class="space-y-3 p-3 sm:space-y-4 sm:p-4 md:p-5"
        >
            <x-slot:header>
                <div class="builder-anchor flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between" data-builder-field="questions" tabindex="-1" :data-invalid="isMarked('questions') ? 'true' : null" :aria-describedby="isMarked('questions') ? 'builderQuestionsError builderQuestionsServerError' : null">
                    <div>
                        <h2 data-builder-label class="text-lg font-semibold text-gray-800 dark:text-white/90">{{ __('online-quiz.manage.question_list') }}</h2>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('online-quiz.manage.questions_description') }}</p>
                        <p id="builderQuestionsError" class="mt-1 text-xs text-error-600 dark:text-error-300" x-show="questionsError()" x-text="questionsError()" x-cloak></p>
                    </div>
                    <div class="flex flex-col gap-2 lg:items-end">
                        <button type="button" data-builder-add-question class="inline-flex items-center justify-center gap-2 rounded-xl border border-brand-200 bg-brand-50 px-4 py-2.5 text-sm font-semibold text-brand-700 transition hover:border-brand-300 hover:bg-brand-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-brand-500/20 dark:bg-brand-500/10 dark:text-brand-200 dark:hover:border-brand-500/40 dark:hover:bg-brand-500/20" @click="addQuestion($el)" :disabled="atQuestionLimit()" :aria-describedby="atQuestionLimit() ? 'onlineQuizQuestionLimit' : null">
                            <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                            <span x-text="atQuestionLimit() ? labels.maxReached : @js(__('games.builder.add_question'))">{{ __('games.builder.add_question') }}</span>
                        </button>
                        <p class="text-xs font-medium text-warning-600 dark:text-warning-300 lg:text-right" tabindex="-1" data-question-limit-hint x-show="atQuestionLimit() && questionLimitMessage()" x-text="questionLimitMessage()" x-cloak></p>
                    </div>
                </div>
            </x-slot:header>

            @error('questions')
                <div :id="showsServerError('questions', questionsError()) ? 'builderQuestionsServerError' : null" x-show="showsServerError('questions', questionsError())" class="rounded-2xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">{{ $message }}</div>
            @enderror

            <div class="rounded-2xl border border-gray-200 bg-gray-50/70 px-4 py-3 text-sm text-gray-600 dark:border-gray-800 dark:bg-white/[0.02] dark:text-gray-300">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="inline-flex items-center gap-2 rounded-full bg-white px-3 py-1 text-xs font-semibold text-gray-700 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-200 dark:ring-gray-700">
                            <x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />
                            <span x-text="questionsCountLabel()">{{ trans_choice('online-quiz.manage.questions', $initialQuestionCount, ['count' => $initialQuestionCount]) }}</span>
                        </span>
                        <span class="inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-semibold ring-1 {{ $isReadyToPlay ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20' }}" :class="isReadyForLive() ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20'">
                            <x-menu.icon name="sparkles" class="h-3.5 w-3.5" />
                            <span x-text="minimumQuestionsLabel()">{{ __('online-quiz.manage.minimum_questions', ['count' => $minimumQuestions]) }}</span>
                        </span>
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400" x-text="readinessHint()">
                        {{ $initialReadinessHint }}
                    </p>
                </div>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs font-medium text-warning-700 dark:text-warning-300" data-incomplete-questions x-show="showIncompleteQuestions()" @unless ($showIncompleteQuestions) x-cloak @endunless>
                    <x-menu.icon name="warning" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span x-text="incompleteQuestionsLabel()">{{ $showIncompleteQuestions ? trans_choice('online-quiz.manage.incomplete_questions', count($initialIncompleteNumbers), ['count' => count($initialIncompleteNumbers), 'list' => $initialIncompleteList]) : '' }}</span>
                    <button type="button" class="inline-flex min-h-10 items-center gap-2 rounded-lg border border-warning-200 bg-white px-3 text-xs font-semibold text-warning-700 transition hover:bg-warning-50 dark:border-warning-500/30 dark:bg-transparent dark:text-warning-300 dark:hover:bg-warning-500/10" @click="goToFirstIncompleteQuestion()">
                        <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                        <span x-text="goToIncompleteLabel()">{{ $showIncompleteQuestions ? __('online-quiz.manage.go_to_incomplete_question', ['number' => $initialIncompleteNumbers[0]]) : '' }}</span>
                    </button>
                </div>
            </div>

            <div class="space-y-3 sm:space-y-4">
                <template x-for="(question, index) in questions" :key="question.uid">
                    <article class="builder-anchor rounded-2xl border border-gray-200 bg-white p-3 shadow-theme-xs sm:p-4 dark:border-gray-800 dark:bg-white/[0.03]" :data-builder-item="question.uid" tabindex="-1" :data-invalid="isQuestionMarked(question) ? 'true' : null" :aria-describedby="isMarked(questionErrorKey(question, 'image')) ? `oq-${question.uid}-image-error` : null">
                        <input type="hidden" :name="questionField(index, 'question_id')" :value="question.question_id || ''">
                        <input type="hidden" :name="questionField(index, questionExistingMediaField(question))" :value="questionExistingMediaValue(question)">
                        <input type="hidden" :name="questionField(index, questionTempMediaField(question))" :value="questionTempMediaValue(question)">
                        <input type="hidden" :name="questionField(index, 'remove_image')" :value="questionRemoveImageValue(question)">
                        <input type="hidden" :name="questionField(index, 'image_preview_url')" :value="questionServerPreviewValue(question)">
                        <input type="hidden" :name="questionField(index, 'image_name')" :value="question.imageName || ''">

                        <div class="mb-2 flex items-start justify-between gap-2 sm:mb-3">
                            <div class="min-w-0">
                                <h3 class="text-base font-semibold text-gray-900 dark:text-white/90" x-text="questionTitle(index)"></h3>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    <span x-text="questionSummary(question)"></span>
                                </p>
                            </div>

                            <button
                                type="button"
                                @click="removeQuestion(index)"
                                :disabled="questions.length <= 1"
                                class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-500 transition hover:border-error-200 hover:bg-error-50 hover:text-error-600 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-error-500/30 dark:hover:bg-error-500/10 dark:hover:text-error-300"
                                aria-label="{{ __('games.builder.remove_question') }}"
                            >
                                <x-menu.icon name="trash-can" class="h-4 w-4" />
                            </button>
                        </div>

                        <div>
                            <label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium" :class="isMarked(questionErrorKey(question, 'text')) ? 'text-error-600 dark:text-error-400' : 'text-gray-700 dark:text-gray-300'" :for="`onlineQuizQuestionText-${question.uid}`">
                                <x-menu.icon name="article" class="h-4 w-4 text-brand-500" />
                                <span>{{ __('online-quiz.manage.question_text') }}<span class="text-error-500">*</span></span>
                            </label>

                            <textarea
                                :id="`onlineQuizQuestionText-${question.uid}`"
                                :name="questionField(index, 'question_text')"
                                x-model="question.question_text"
                                @input="clearFieldError(index, 'question_text')"
                                @blur="markQuestionTouched(question, 'question_text')"
                                rows="2"
                                maxlength="1000"
                                required
                                :aria-invalid="isMarked(questionErrorKey(question, 'text')) ? 'true' : null"
                                :aria-describedby="isMarked(questionErrorKey(question, 'text')) ? `oq-${question.uid}-text-error` : null"
                                class="block max-h-64 min-h-20 w-full resize-none rounded-xl border border-gray-200 bg-white px-3 py-2.5 text-base leading-6 text-gray-800 outline-hidden transition field-sizing-content placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 sm:min-h-24 sm:resize-y sm:px-4 sm:py-3 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-gray-500"
                                placeholder="{{ __('online-quiz.manage.question_text_placeholder') }}"
                            ></textarea>

                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <img
                                    x-show="questionHasImage(question) && question.imagePreviewUrl"
                                    x-cloak
                                    :src="question.imagePreviewUrl"
                                    :alt="imagePreviewAlt(question, index)"
                                    class="h-10 w-10 shrink-0 rounded-lg border border-gray-200 bg-white object-cover sm:h-14 sm:w-14 dark:border-gray-700 dark:bg-gray-900"
                                >

                                <button
                                    type="button"
                                    x-show="questionHasImage(question) && question.imagePreviewUrl"
                                    x-cloak
                                    @click="window.open(question.imagePreviewUrl, '_blank')"
                                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-600 transition hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300"
                                    :aria-label="@js(__('games.builder.preview_image'))"
                                    :title="@js(__('games.builder.preview_image'))"
                                >
                                    <x-menu.icon name="eye" class="h-4 w-4" />
                                </button>

                                <button
                                    type="button"
                                    x-show="questionHasImage(question)"
                                    x-cloak
                                    @click="clearQuestionImage(question)"
                                    class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-error-200 text-error-500 transition hover:bg-error-50 dark:border-error-500/30 dark:hover:bg-error-500/10"
                                    :aria-label="@js(__('games.builder.clear_image'))"
                                    :title="@js(__('games.builder.clear_image'))"
                                >
                                    <x-menu.icon name="trash-can" class="h-4 w-4" />
                                </button>

                                @if ($imageReuseEnabled ?? false)
                                    <button
                                        type="button"
                                        x-show="canReuseImage(question)"
                                        x-cloak
                                        @click="openImageReuse(question)"
                                        aria-haspopup="dialog"
                                        class="inline-flex h-10 min-w-10 shrink-0 items-center justify-center gap-2 rounded-lg border border-gray-200 px-2.5 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:text-brand-600 sm:px-3 dark:border-gray-700 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300"
                                        title="{{ __('games.builder.reuse_image') }}"
                                    >
                                        <x-menu.icon name="copy" class="h-4 w-4" aria-hidden="true" />
                                        <span class="sr-only sm:not-sr-only">{{ __('games.builder.reuse_image') }}</span>
                                    </button>
                                @endif

                                <label class="relative inline-flex h-10 cursor-pointer items-center gap-2 rounded-lg border border-dashed border-gray-300 bg-white px-3 text-sm font-medium text-gray-600 transition hover:border-brand-300 hover:text-brand-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-brand-500/40 dark:hover:text-brand-300 has-[input:focus-visible]:border-brand-400 has-[input:focus-visible]:ring-3 has-[input:focus-visible]:ring-brand-500/20">
                                    <x-menu.icon name="image" class="h-4 w-4" aria-hidden="true" />
                                    <span :class="questionHasImage(question) && !question.imageUploading ? 'sr-only sm:not-sr-only' : ''" x-text="question.imageUploading
                                        ? labels.imageUploading
                                        : (questionHasImage(question) ? @js(__('games.builder.replace_image')) : @js(__('games.builder.upload_image')))">{{ __('games.builder.upload_image') }}</span>
                                    <input type="file" data-builder-image accept="{{ implode(',', \App\Support\UploadPolicy::displayImageAccept()) }}" class="sr-only" :disabled="question.imageUploading" @click="clearFieldError(index, 'image')" @change="uploadQuestionImage(question, $event)">
                                </label>

                                @if ($imageReuseEnabled ?? false)
                                    <p class="inline-flex w-full items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400" x-show="imageSharedCount(question) > 0" x-cloak>
                                        <x-menu.icon name="copy" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                        <span x-text="@js(__('games.builder.image_shared_count', ['count' => '__COUNT__'])).replace('__COUNT__', imageSharedCount(question))"></span>
                                    </p>
                                @endif
                                <p :id="`oq-${question.uid}-image-error`" class="w-full text-xs text-error-600 dark:text-error-300" x-show="question.imageError || fieldError(index, 'image')" x-text="question.imageError || fieldError(index, 'image')" data-question-image-error x-cloak></p>
                                <p class="w-full text-xs text-gray-500 dark:text-gray-400" role="status" x-show="question.imageProcessing" x-text="labels.imageProcessing" x-cloak></p>
                            </div>

                            <p :id="`oq-${question.uid}-text-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="fieldError(index, 'question_text')" x-text="fieldError(index, 'question_text')" x-cloak></p>
                        </div>

                        <input type="hidden" :name="questionField(index, 'correct_option')" :value="questionCorrectOptionValue(question)">

                        <div class="mt-3 grid grid-cols-1 gap-2 md:grid-cols-2 md:gap-3">
                            @foreach (['a', 'b', 'c', 'd'] as $optionKey)
                                @php
                                    $optionIndex = ['a' => 0, 'b' => 1, 'c' => 2, 'd' => 3][$optionKey];
                                    $optionOptional = in_array($optionKey, ['c', 'd'], true);
                                @endphp
                                <div>
                                    <div
                                        class="flex min-h-12 items-center gap-1 rounded-xl border px-1 transition"
                                        :class="optionCardClass(question, {{ $optionIndex }}, 'option_{{ $optionKey }}')"
                                        data-fx-field
                                    >
                                        <button
                                            type="button"
                                            data-builder-correct
                                            class="tap-target mx-2 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border transition disabled:cursor-not-allowed"
                                            :class="optionCheckClass(question, {{ $optionIndex }}, 'option_{{ $optionKey }}')"
                                            @click.stop="setCorrectOption(question, {{ $optionIndex }}, 'option_{{ $optionKey }}'); clearFieldError(index, 'correct_option')"
                                            :aria-pressed="isOptionSelected(question, {{ $optionIndex }}) ? 'true' : 'false'"
                                            :disabled="!optionSelectable(question, 'option_{{ $optionKey }}')"
                                            :aria-invalid="isMarked(questionErrorKey(question, 'correct')) ? 'true' : null"
                                            :aria-describedby="isMarked(questionErrorKey(question, 'correct')) ? `oq-${question.uid}-correct-error` : null"
                                            aria-label="{{ __('common.mark_correct') }}"
                                        >
                                            <x-menu.icon name="check" class="h-3.5 w-3.5" aria-hidden="true" />
                                        </button>
                                        <input
                                            :id="`onlineQuizOption{{ strtoupper($optionKey) }}-${question.uid}`"
                                            :name="questionField(index, 'option_{{ $optionKey }}')"
                                            x-model="question.option_{{ $optionKey }}"
                                            @input="handleOptionInput(question, 'option_{{ $optionKey }}'); clearFieldError(index, 'option_{{ $optionKey }}'); clearFieldError(index, 'correct_option')"
                                            @blur="markQuestionTouched(question, 'option_{{ $optionKey }}')"
                                            type="text"
                                            maxlength="255"
                                            enterkeyhint="next"
                                            @unless($optionOptional) required @endunless
                                            :aria-label="optionFieldLabel('option_{{ $optionKey }}')"
                                            :aria-invalid="isMarked(questionErrorKey(question, 'option_{{ $optionKey }}')) ? 'true' : null"
                                            :aria-describedby="isMarked(questionErrorKey(question, 'option_{{ $optionKey }}')) ? `oq-${question.uid}-option_{{ $optionKey }}-error` : null"
                                            class="h-10 min-w-0 flex-1 bg-transparent px-1 text-base text-current outline-hidden placeholder:text-gray-400 sm:text-sm dark:placeholder:text-gray-500"
                                            :placeholder="optionPlaceholder('{{ strtoupper($optionKey) }}'{{ $optionOptional ? ', true' : '' }})"
                                        >
                                        <x-games.fx-button class="fx-open shrink-0" />
                                    </div>
                                    <p :id="`oq-${question.uid}-option_{{ $optionKey }}-error`" class="mt-1.5 text-xs text-error-600 dark:text-error-300" x-show="fieldError(index, 'option_{{ $optionKey }}')" x-text="fieldError(index, 'option_{{ $optionKey }}')" x-cloak></p>
                                </div>
                            @endforeach
                        </div>

                        <p :id="`oq-${question.uid}-correct-error`" class="mt-3 text-xs text-error-600 dark:text-error-300" x-show="fieldError(index, 'correct_option')" x-text="fieldError(index, 'correct_option')" x-cloak></p>

                        <div class="mt-3 grid gap-3 sm:mt-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium" :class="isMarked(questionErrorKey(question, 'time')) ? 'text-error-600 dark:text-error-400' : 'text-gray-700 dark:text-gray-300'" :for="`onlineQuizTime-${question.uid}`">
                                    <x-menu.icon name="clock" class="h-4 w-4 text-brand-500" />
                                    {{ __('online-quiz.manage.time_limit') }}
                                </label>
                                <input
                                    :id="`onlineQuizTime-${question.uid}`"
                                    :name="questionField(index, 'time_limit_sec')"
                                    x-model="question.time_limit_sec"
                                    @input="clearFieldError(index, 'time_limit_sec')"
                                    @blur="markQuestionTouched(question, 'time_limit_sec')"
                                    type="number"
                                    min="5"
                                    max="120"
                                    enterkeyhint="next"
                                    :aria-invalid="isMarked(questionErrorKey(question, 'time')) ? 'true' : null"
                                    :aria-describedby="isMarked(questionErrorKey(question, 'time')) ? `oq-${question.uid}-time-error` : null"
                                    class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                                >
                                <p :id="`oq-${question.uid}-time-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="fieldError(index, 'time_limit_sec')" x-text="fieldError(index, 'time_limit_sec')" x-cloak></p>
                            </div>

                            <div>
                                <label class="mb-1.5 inline-flex items-center gap-2 text-sm font-medium" :class="isMarked(questionErrorKey(question, 'points')) ? 'text-error-600 dark:text-error-400' : 'text-gray-700 dark:text-gray-300'" :for="`onlineQuizPoints-${question.uid}`">
                                    <x-menu.icon name="sparkles" class="h-4 w-4 text-brand-500" />
                                    {{ __('online-quiz.manage.points') }}
                                </label>
                                <input
                                    :id="`onlineQuizPoints-${question.uid}`"
                                    :name="questionField(index, 'points')"
                                    x-model="question.points"
                                    @input="clearFieldError(index, 'points')"
                                    @blur="markQuestionTouched(question, 'points')"
                                    type="number"
                                    min="100"
                                    max="5000"
                                    enterkeyhint="next"
                                    :aria-invalid="isMarked(questionErrorKey(question, 'points')) ? 'true' : null"
                                    :aria-describedby="isMarked(questionErrorKey(question, 'points')) ? `oq-${question.uid}-points-error` : null"
                                    class="h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base text-gray-800 outline-hidden transition focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 sm:text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-white/90"
                                >
                                <p :id="`oq-${question.uid}-points-error`" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="fieldError(index, 'points')" x-text="fieldError(index, 'points')" x-cloak></p>
                            </div>
                        </div>
                    </article>
                </template>
            </div>

            <div class="flex flex-col items-center gap-2 pt-2">
                <button type="button" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:bg-gray-50 hover:text-brand-600 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:border-brand-500/30 dark:hover:bg-white/5 dark:hover:text-brand-300" @click="addQuestion($el)" :disabled="atQuestionLimit()" :aria-describedby="atQuestionLimit() ? 'onlineQuizQuestionLimit' : null">
                    <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                    <span x-text="atQuestionLimit() ? labels.maxReached : @js(__('games.builder.add_question'))">{{ __('games.builder.add_question') }}</span>
                </button>
                <p id="onlineQuizQuestionLimit" class="text-center text-xs font-medium text-warning-600 dark:text-warning-300" role="status" tabindex="-1" data-question-limit-hint x-show="atQuestionLimit() && questionLimitMessage()" x-text="questionLimitMessage()" x-cloak></p>
            </div>
        </x-games.builder-panel>

        <x-games.builder-footer>
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div class="text-sm text-gray-500 dark:text-gray-400">
                    <span x-text="readinessHint()">
                        {{ $initialReadinessHint }}
                    </span>
                </div>

                <div class="flex flex-wrap justify-end gap-3">
                    <a href="{{ route('games.online-quiz.hub', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 shadow-theme-xs transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5">
                        {{ __('online-quiz.manage.cancel') }}
                    </a>
                    <button type="submit" :disabled="submitting" :aria-busy="submitting ? 'true' : 'false'" class="inline-flex items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 py-2.5 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 disabled:cursor-not-allowed disabled:opacity-70">
                        <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                        <span x-text="submitting ? @js(__('games.builder.saving')) : @js($isEdit ? __('games.update_set') : __('online-quiz.manage.save_subject'))">{{ $isEdit ? __('games.update_set') : __('online-quiz.manage.save_subject') }}</span>
                    </button>
                </div>
            </div>
        </x-games.builder-footer>
    </form>

    @if ($imageReuseEnabled ?? false)
        @include('pages.games.partials.question-image-reuse-dialog')
    @endif
</div>
