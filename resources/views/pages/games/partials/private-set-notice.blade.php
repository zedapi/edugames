@php
    use App\Services\Games\GameContentService;

    $noticeOwner = auth()->check() && (int) $set->owner_id === (int) auth()->id();
    $noticeVisible = $noticeOwner && $set->visibility !== GameContentService::VISIBILITY_PUBLIC;
    $noticeBelowMinimum = (int) $set->items_count < GameContentService::PUBLIC_MIN_ITEMS;
@endphp

@if ($noticeVisible)
    <div
        class="flex flex-col gap-3 border-b border-warning-100 bg-warning-50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between dark:border-warning-500/20 dark:bg-warning-500/10"
        x-data="gameSetPublishNotice({
            action: @js(route('games.visibility.update', ['locale' => app()->getLocale(), 'contentSet' => $set])),
            actionFailedMessage: @js(__('games.copy_failed')),
        })"
    >
        <div class="flex items-start gap-3">
            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-warning-100 text-warning-600 dark:bg-warning-500/20 dark:text-warning-200">
                <x-menu.icon name="warning" class="h-5 w-5" aria-hidden="true" />
            </span>
            <div class="min-w-0">
                <p class="text-sm font-semibold text-gray-900 dark:text-white/90">{{ __('games.private_share.title') }}</p>
                <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">
                    {{ $noticeBelowMinimum
                        ? __('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS])
                        : __('games.private_share.notice_text') }}
                </p>
            </div>
        </div>

        @if (! $noticeBelowMinimum)
            <button
                type="button"
                class="inline-flex h-11 shrink-0 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-medium text-white shadow-theme-xs transition hover:bg-brand-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 disabled:cursor-not-allowed disabled:opacity-70"
                :disabled="publishing"
                x-on:click="publish()"
            >
                <x-menu.icon name="globe" class="h-4 w-4" aria-hidden="true" />
                {{ __('games.private_share.publish') }}
            </button>
        @endif
    </div>
@endif
