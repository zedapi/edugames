@php
    use App\Services\Games\GameContentService;

    /** @var \App\Models\OnlineQuizSubject $subject */
    $subject = $entry['model'];
    $questionCount = (int) $entry['question_count'];
    $canPlay = (bool) $entry['can_play'];
    $missingQuestions = max(0, (int) $entry['minimum'] - $questionCount);
    $isPublic = $subject->visibility === GameContentService::VISIBILITY_PUBLIC;
    $questionsUrl = route('games.online-quiz.subjects.show', ['locale' => app()->getLocale(), 'subject' => $subject]);
    $reportsUrl = route('games.online-quiz.subjects.reports', ['locale' => app()->getLocale(), 'subject' => $subject]);
    $launchUrl = route('games.online-quiz.live', ['locale' => app()->getLocale(), 'subject' => $subject->getKey()]);
    $fallbackCover = trim((string) config('games.catalog.online_quiz.image'));
    $gradeBadge = $subject->gradeBadge();
    $authorName = trim((string) ($subject->user?->name ?? ''));
    $chip = 'inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800';
    $secondaryButton = 'inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl border border-gray-200 bg-white/90 px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30';
@endphp

<article class="group relative flex h-full flex-col overflow-hidden rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30">
    <a href="{{ $questionsUrl }}" class="absolute inset-0 z-0 rounded-[10px]" aria-label="{{ $subject->name }}"></a>

    <div class="relative z-10 pointer-events-none">
        <div class="aspect-[16/9] overflow-hidden border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
            @if ($subject->cover_url)
                <img src="{{ $subject->card_cover_url }}" alt="{{ $subject->name }}" class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]" loading="lazy">
            @elseif ($fallbackCover !== '')
                <img src="{{ asset($fallbackCover) }}" alt="" class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]" loading="lazy">
            @endif
        </div>
    </div>

    <div class="relative z-10 flex flex-1 flex-col p-4 pointer-events-none">
        <h2 class="line-clamp-2 text-base font-semibold tracking-tight text-gray-900 dark:text-white/90 sm:text-lg">{{ $subject->name }}</h2>
        <p class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $subject->description ?: __('games.no_description') }}</p>

        <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-2.5 py-1 text-brand-700 ring-1 ring-brand-100 dark:bg-brand-500/10 dark:text-brand-200 dark:ring-brand-500/20">
                <x-menu.icon name="game" class="h-3.5 w-3.5" />
                <span class="whitespace-nowrap">{{ __('games.my_games.tab_quiz') }}</span>
            </span>
            @if ($gradeBadge)
                <span class="{{ $chip }}">
                    <x-menu.icon name="layer-group" class="h-3.5 w-3.5 text-brand-500" />
                    <span class="whitespace-nowrap">{{ $gradeBadge }}</span>
                </span>
            @endif
            <span class="{{ $chip }}">
                <x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />
                {{ trans_choice('online-quiz.manage.questions', $questionCount, ['count' => $questionCount]) }}
            </span>
            @unless ($isPublic)
                <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700">
                    <x-menu.icon name="lock" class="h-3.5 w-3.5" aria-hidden="true" />
                    {{ __('games.private_label') }}
                </span>
            @endunless
        </div>

        @if (! $canPlay)
            <p class="mt-4 flex items-start gap-2 rounded-xl border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                <x-menu.icon name="warning" class="h-4 w-4 shrink-0" aria-hidden="true" />
                <span>{{ trans_choice('online-quiz.manage.need_more_questions', $missingQuestions, ['count' => $missingQuestions]) }}</span>
            </p>
        @endif

        @if ($authorName !== '')
            <div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" />
                <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $authorName]) }}</span>
                <x-verified-badge :user="$subject->user" />
            </div>
        @endif

        <div class="mt-auto flex flex-col gap-2 pt-4 pointer-events-auto">
            @if ($canPlay)
                <a href="{{ $launchUrl }}" class="relative z-20 inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:-translate-y-0.5 hover:bg-brand-600 hover:shadow-theme-md">
                    <x-menu.icon name="play-circle" class="h-4 w-4" />
                    {{ __('online-quiz.manage.open_live') }}
                </a>
            @endif
            <a href="{{ $questionsUrl }}" class="{{ $secondaryButton }}">
                <x-menu.icon name="article" class="h-4 w-4" />
                {{ __('online-quiz.manage.open_questions') }}
            </a>
            <a href="{{ $reportsUrl }}" class="{{ $secondaryButton }}">
                <x-menu.icon name="trending-up" class="h-4 w-4" />
                {{ __('online-quiz.manage.open_reports') }}
            </a>
        </div>
    </div>
</article>
