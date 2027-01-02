@props(['lesson'])

@php
    $offered = app(\App\Services\Lessons\LessonRatings::class)->accepts(auth()->user(), $lesson)
        && ! app(\App\Services\Auth\AdminImpersonationService::class)->isActive(request());
@endphp

@if ($offered)
    <div
        class="lesson-rating"
        tabindex="-1"
        data-lesson-rating="{{ $lesson->uuid }}"
        data-url="{{ route('lessons.rate', ['locale' => $lesson->language, 'slug' => $lesson->slug], false) }}"
        data-sending="{{ __('lessons.rating.sending') }}"
        data-thanks="{{ __('lessons.rating.thanks') }}"
        data-failed="{{ __('lessons.rating.failed') }}"
        hidden
    >
        <div class="lesson-rating__panel" role="dialog" aria-modal="true" aria-labelledby="lessonRatingTitle">
            <div class="lesson-rating__form" data-rating-form>
                <div class="lesson-rating__ask">
                    <h2 class="lesson-rating__title" id="lessonRatingTitle">{{ __('lessons.rating.title') }}</h2>
                    <div class="lesson-rating__stars" role="group" aria-label="{{ __('lessons.rating.stars') }}">
                        @foreach (__('lessons.rating.words') as $star => $word)
                            <button type="button" aria-pressed="false" aria-label="{{ trans_choice('lessons.rating.star', $star, ['count' => $star]) }}" data-star="{{ $star }}" data-word="{{ $word }}">
                                <svg viewBox="0 0 48 48" aria-hidden="true">
                                    <path class="lesson-rating__star" d="M24 5.5l5.7 11.6 12.8 1.9-9.3 9 2.2 12.7L24 34.7l-11.4 6 2.2-12.7-9.3-9 12.8-1.9z" />
                                    <path class="lesson-rating__glint" d="M14.2 21.6l6.9-1 3-6.2" />
                                </svg>
                            </button>
                        @endforeach
                    </div>
                    <p class="lesson-rating__word" aria-live="polite" data-rating-word></p>
                </div>
                <div class="lesson-rating__more" data-rating-more hidden>
                    <div class="lesson-rating__write">
                        <label class="lesson-rating__label" for="lessonRatingComment">{{ __('lessons.rating.hint') }}</label>
                        <textarea class="lesson-rating__comment ym-disable-keys" id="lessonRatingComment" rows="2" maxlength="{{ \App\Services\Lessons\LessonRatings::COMMENT_MAX }}" data-rating-comment></textarea>
                        <button type="button" class="lesson-rating__send" data-rating-send>{{ __('lessons.rating.send') }}</button>
                    </div>
                </div>
            </div>
            <p class="lesson-rating__said" role="status" data-rating-said></p>
            <button type="button" class="lesson-rating__send" data-rating-done data-rating-close hidden>{{ __('lessons.rating.close') }}</button>
            <button type="button" class="lesson-rating__close" aria-label="{{ __('lessons.rating.close') }}" data-rating-cross data-rating-close><x-menu.icon name="x" aria-hidden="true" /></button>
        </div>
    </div>
@endif
