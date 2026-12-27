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
                <h2 class="lesson-rating__title" id="lessonRatingTitle">{{ __('lessons.rating.title') }}</h2>
                <div class="lesson-rating__stars" role="group" aria-label="{{ __('lessons.rating.stars') }}">
                    @foreach (range(1, 5) as $star)
                        <button type="button" aria-pressed="false" aria-label="{{ trans_choice('lessons.rating.star', $star, ['count' => $star]) }}" data-star="{{ $star }}"><x-menu.icon name="star-solid" aria-hidden="true" /></button>
                    @endforeach
                </div>
                <textarea class="lesson-rating__comment ym-disable-keys" maxlength="{{ \App\Services\Lessons\LessonRatings::COMMENT_MAX }}" aria-label="{{ __('lessons.rating.comment') }}" placeholder="{{ __('lessons.rating.hint') }}" data-rating-comment></textarea>
                <div class="lesson-rating__acts">
                    <button type="button" class="lesson-rating__send" data-rating-send disabled>{{ __('lessons.rating.send') }}</button>
                    <button type="button" class="lesson-rating__later" data-rating-close>{{ __('lessons.rating.later') }}</button>
                </div>
            </div>
            <p class="lesson-rating__said" role="status" data-rating-said></p>
            <button type="button" class="lesson-rating__send" data-rating-done data-rating-close hidden>{{ __('lessons.rating.close') }}</button>
        </div>
    </div>
@endif
