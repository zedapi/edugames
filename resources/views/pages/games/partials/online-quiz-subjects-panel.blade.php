@php
    use App\Services\Games\GameContentService;

    $oqFallbackCover = trim((string) config('games.catalog.online_quiz.image'));
    $oqFiltered = $selectedGradeId !== '' || $selectedSubjectId !== '' || $selectedLanguage !== '' || $searchQuery !== '' || $selectedStatus !== '';
    $oqPublicScope = $panelScope === GameContentService::VISIBILITY_PUBLIC;
    $oqCardTab = $oqPublicScope ? GameContentService::VISIBILITY_PUBLIC : 'me';
@endphp

@if ($oqPublicScope)
    <div x-show="false" class="dashboard-surface-body" aria-hidden="true">
        <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
            @for ($i = 0; $i < 6; $i++)
                <div class="h-80 rounded-[10px] border border-gray-100 bg-gray-50 motion-safe:animate-pulse dark:border-gray-800 dark:bg-white/[0.03]"></div>
            @endfor
        </div>
    </div>
@endif

<div x-show="activeTab === @js($panelScope)" x-cloak id="online-quiz-panel-{{ $panelScope }}" role="tabpanel" aria-labelledby="online-quiz-panel-tab-{{ $panelScope }}" class="flex min-h-0 flex-auto flex-col">
            <div class="dashboard-surface-body flex min-h-0 flex-auto flex-col">
                @if ($subjects->isEmpty())
                    <div class="dashboard-empty-state flex-auto">
                        <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                            @if ($oqFiltered)
                                <x-menu.icon name="filter" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                            @elseif ($oqPublicScope)
                                <x-menu.icon name="shield-check" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                            @else
                                <x-menu.icon name="game" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                            @endif
                        </div>

                        <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">
                            @if ($oqFiltered)
                                {{ __('online-quiz.manage.empty_filtered_title') }}
                            @elseif ($oqPublicScope)
                                {{ __('online-quiz.manage.empty_public_title') }}
                            @else
                                {{ __('online-quiz.manage.empty_title') }}
                            @endif
                        </h2>

                        <p class="mt-2 max-w-md text-sm leading-6 text-gray-600 dark:text-gray-400">
                            @if ($oqFiltered)
                                {{ __('online-quiz.manage.empty_filtered_text') }}
                            @elseif ($oqPublicScope)
                                {{ __('online-quiz.manage.empty_public_text') }}
                            @else
                                {{ __('online-quiz.manage.empty_text') }}
                            @endif
                        </p>

                        @if ($oqFiltered)
                            <a
                                href="{{ url()->current() }}"
                                :href="tabUrl(@js(url()->current()))"
                                class="mt-5 inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5"
                            >
                                <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                                {{ __('games.reset_filters') }}
                            </a>
                        @elseif (! $oqPublicScope)
                            <a
                                href="{{ $createUrl }}"
                                class="mt-5 inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-brand-300 bg-white px-4 py-2.5 text-sm font-semibold text-brand-600 shadow-theme-xs transition hover:bg-brand-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 dark:border-brand-500/40 dark:bg-transparent dark:text-brand-300 dark:hover:bg-brand-500/10"
                            >
                                <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                {{ __('games.create_set_action') }}
                            </a>
                        @endif
                    </div>
                @else
                    <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                        @foreach ($subjects as $entry)
                            @php
                                /** @var \App\Models\OnlineQuizSubject $subject */
                                $subject = $entry['model'];
                                $questionCount = (int) $entry['question_count'];
                                $canPlay = (bool) $entry['can_play'];
                                $missingQuestions = max(0, (int) $entry['minimum'] - $questionCount);
                                $subjectLabel = $subject->subject?->localizedName() ?: __('games.other_subject');
                                $gradeBadge = $subject->gradeBadge();
                                $canManage = auth()->check() && (int) $subject->user_id === (int) auth()->id();
                                $questionsUrl = $canManage ? route('games.online-quiz.subjects.show', ['locale' => app()->getLocale(), 'subject' => $subject]) : null;
                                $reportsUrl = $canManage ? route('games.online-quiz.subjects.reports', ['locale' => app()->getLocale(), 'subject' => $subject]) : null;
                                $launchUrl = route('games.online-quiz.live', ['locale' => app()->getLocale(), 'subject' => $subject->getKey()]);
                                $visibilityUrl = $canManage ? route('games.online-quiz.subjects.visibility.update', ['locale' => app()->getLocale(), 'subject' => $subject]) : null;
                                $metaUrl = $canManage ? route('games.online-quiz.subjects.meta.update', ['locale' => app()->getLocale(), 'subject' => $subject]) : null;
                                $deleteUrl = $canManage ? route('games.online-quiz.subjects.destroy', ['locale' => app()->getLocale(), 'subject' => $subject]) : null;
                                $cardUrl = $canManage ? $questionsUrl : ($canPlay ? $launchUrl : null);
                                $createdLabel = optional($subject->created_at)->format('d.m.Y');
                                $authorName = trim((string) ($subject->user?->name ?? ''));
                                $visibility = $subject->visibility === GameContentService::VISIBILITY_PUBLIC
                                    ? GameContentService::VISIBILITY_PUBLIC
                                    : GameContentService::VISIBILITY_PRIVATE;
                            @endphp

                            <article
                                @class([
                                    'group relative flex h-full flex-col overflow-visible rounded-[10px] border border-gray-200 bg-white shadow-theme-xs transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-theme-md dark:border-gray-800 dark:bg-gray-900/40 dark:hover:border-brand-500/30',
                                    'cursor-pointer' => $cardUrl,
                                ])
                                x-data="{
                                    ...gameHubSetCard({
                                        visibility: @js($visibility),
                                        setKey: @js('quiz-'.$subject->getKey()),
                                        activeTab: @js($oqCardTab),
                                        itemsCount: {{ $questionCount }},
                                        publicMinItems: {{ GameContentService::PUBLIC_MIN_ITEMS }},
                                        linkCopiedMessage: @js(__('games.link_copied')),
                                        copyFailedMessage: @js(__('games.copy_failed')),
                                        visibilityUpdatedMessage: @js(__('games.messages.visibility_updated')),
                                        visibilityFailedMessage: @js(__('games.messages.visibility_failed')),
                                        publicRequiresMinMessage: @js(__('games.public_requires_min', ['min' => GameContentService::PUBLIC_MIN_ITEMS])),
                                    }),
                                    menuId: 'online-quiz-{{ $panelScope }}-card-menu-{{ $subject->getKey() }}',
                                    openMenu() {
                                        this.menuOpen = true;
                                        this.$nextTick(() => this.$refs.firstMenuItem?.focus());
                                    },
                                    closeMenu(restoreFocus = false) {
                                        this.menuOpen = false;

                                        if (restoreFocus) {
                                            this.$nextTick(() => this.$refs.menuTrigger?.focus());
                                        }
                                    },
                                    toggleMenu() {
                                        if (this.menuOpen) {
                                            this.closeMenu(true);
                                            return;
                                        }

                                        this.openMenu();
                                    },
                                }"
                                :class="menuOpen ? 'z-30' : 'z-0'"
                                @hub-set-visibility.window="syncVisibility($event.detail)"
                                @keydown.escape.stop="closeMenu(true)"
                            >
                                @if ($cardUrl)
                                    <a
                                        href="{{ $cardUrl }}"
                                        class="absolute inset-0 z-0 rounded-[10px]"
                                        aria-label="{{ $subject->name }}"
                                    ></a>
                                @endif

                                <div class="relative z-10 pointer-events-none">
                                    <div class="aspect-[16/9] overflow-hidden rounded-t-[10px] border-b border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-900">
                                        @if ($subject->cover_url)
                                            <img
                                                src="{{ $subject->card_cover_url }}"
                                                alt="{{ $subject->name }}"
                                                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                                loading="lazy"
                                            >
                                        @elseif ($oqFallbackCover !== '')
                                            <img
                                                src="{{ asset($oqFallbackCover) }}"
                                                alt=""
                                                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.03]"
                                                loading="lazy"
                                            >
                                        @endif
                                    </div>
                                </div>

                                @if ($canManage)
                                    <div class="absolute right-4 top-4 z-40" x-on:click.outside="closeMenu()">
                                        <x-games.card-menu-button x-ref="menuTrigger" click="toggleMenu()" controls="menuId" />

                                        <div
                                            :id="menuId"
                                            x-show="menuOpen"
                                            x-cloak
                                            role="menu"
                                            class="absolute right-0 top-14 z-50 w-72 rounded-2xl border border-gray-200 bg-white p-2 shadow-2xl dark:border-gray-700 dark:bg-gray-900"
                                        >
                                            <button x-ref="firstMenuItem" type="button" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]" @click.stop="copyLink(@js($launchUrl))">
                                                <x-menu.icon name="share" class="h-4 w-4 text-brand-500" />
                                                {{ __('games.share_set') }}
                                            </button>
                                            <button
                                                type="button"
                                                role="menuitem"
                                                class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-60 dark:text-gray-200 dark:hover:bg-white/[0.04]"
                                                @click.stop="changeVisibility(visibility === 'public' ? 'private' : 'public', @js($visibilityUrl))"
                                                :disabled="toggling"
                                            >
                                                <x-menu.icon name="globe" class="h-4 w-4 text-brand-500" />
                                                <span x-text="visibility === 'public' ? @js(__('games.make_private')) : @js(__('games.make_public'))"></span>
                                            </button>
                                            <button
                                                type="button"
                                                role="menuitem"
                                                class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]"
                                                @click.stop="$dispatch('open-edit-meta', { action: @js($metaUrl), title: @js($subject->name), description: @js((string) $subject->description) }); closeMenu();"
                                            >
                                                <x-menu.icon name="info" class="h-4 w-4 text-brand-500" />
                                                {{ __('games.card_edit.action') }}
                                            </button>
                                            <a href="{{ $reportsUrl }}" role="menuitem" class="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]">
                                                <x-menu.icon name="trending-up" class="h-4 w-4 text-brand-500" />
                                                {{ __('online-quiz.manage.open_reports') }}
                                            </a>
                                            <button
                                                type="button"
                                                role="menuitem"
                                                class="mt-1 flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium text-error-600 transition hover:bg-error-50 dark:text-error-300 dark:hover:bg-error-500/10"
                                                @click.stop="$dispatch('open-delete', { action: @js($deleteUrl), title: @js($subject->name) }); closeMenu();"
                                            >
                                                <x-menu.icon name="trash-can" class="h-4 w-4" />
                                                {{ __('online-quiz.manage.delete') }}
                                            </button>
                                            <div class="mt-1 rounded-xl bg-gray-50 px-3 py-3 text-xs text-gray-500 dark:bg-white/[0.04] dark:text-gray-400">
                                                <div class="flex items-center gap-2">
                                                    <x-menu.icon name="calendar" class="h-3.5 w-3.5 text-brand-500" />
                                                    {{ __('games.created_at_label', ['date' => $createdLabel]) }}
                                                </div>
                                                <div class="mt-1 flex items-center gap-2">
                                                    <x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />
                                                    {{ trans_choice('online-quiz.manage.questions', $questionCount, ['count' => $questionCount]) }}
                                                </div>
                                                <div class="mt-1 flex items-center gap-2">
                                                    <x-menu.icon name="clock" class="h-3.5 w-3.5 text-brand-500" />
                                                    {{ __('online-quiz.manage.readiness_status', ['status' => $canPlay ? __('online-quiz.manage.ready') : __('online-quiz.manage.not_ready')]) }}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endif

                                <div class="relative z-10 flex flex-1 flex-col p-4 pointer-events-none">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <h2 class="line-clamp-2 text-base font-semibold tracking-tight text-gray-900 dark:text-white/90 sm:text-lg">{{ $subject->name }}</h2>
                                            <p class="mt-1 line-clamp-2 text-sm leading-6 text-gray-500 dark:text-gray-400">{{ $subject->description ?: __('games.no_description') }}</p>
                                        </div>
                                        <span class="inline-flex shrink-0 items-center rounded-full px-2.5 py-1 text-[11px] font-semibold ring-1 {{ $canPlay ? 'bg-success-50 text-success-700 ring-success-100 dark:bg-success-500/10 dark:text-success-300 dark:ring-success-500/20' : 'bg-warning-50 text-warning-700 ring-warning-100 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20' }}">
                                            {{ $canPlay ? __('online-quiz.manage.ready') : __('online-quiz.manage.not_ready') }}
                                        </span>
                                    </div>

                                    @if ($authorName !== '')
                                        <div class="mt-3 flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                            <x-menu.icon name="user-profile" class="h-4 w-4 shrink-0" />
                                            <span class="min-w-0 truncate">{{ __('games.by_author', ['name' => $authorName]) }}</span>
                                            <x-verified-badge :user="$subject->user" />
                                        </div>
                                    @endif

                                    <div class="mt-3 flex flex-wrap gap-2 text-[11px] font-medium text-gray-500 dark:text-gray-400">
                                        @if ($gradeBadge)
                                            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                                <x-menu.icon name="layer-group" class="h-3.5 w-3.5 text-brand-500" />
                                                <span class="whitespace-nowrap">{{ $gradeBadge }}</span>
                                            </span>
                                        @endif
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                            <x-menu.icon name="book-open" class="h-3.5 w-3.5 text-brand-500" />
                                            <span class="truncate">{{ $subjectLabel }}</span>
                                        </span>
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                            <x-menu.icon name="sparkles" class="h-3.5 w-3.5 text-brand-500" />
                                            {{ strtoupper((string) ($subject->language ?? app()->getLocale())) }}
                                        </span>
                                        <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-50 px-2.5 py-1 ring-1 ring-gray-100 dark:bg-white/[0.04] dark:ring-gray-800">
                                            <x-menu.icon name="article" class="h-3.5 w-3.5 text-brand-500" />
                                            {{ trans_choice('online-quiz.manage.questions', $questionCount, ['count' => $questionCount]) }}
                                        </span>
                                        <span
                                            x-show="visibility !== 'public'"
                                            @if ($visibility === GameContentService::VISIBILITY_PUBLIC) style="display: none;" @endif
                                            class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-semibold text-gray-600 ring-1 ring-gray-200 dark:bg-white/5 dark:text-gray-300 dark:ring-gray-700"
                                        >
                                            <x-menu.icon name="lock" class="h-3.5 w-3.5" aria-hidden="true" />
                                            <span x-text="@js(__('games.private_label'))">@if ($visibility !== GameContentService::VISIBILITY_PUBLIC){{ __('games.private_label') }}@endif</span>
                                        </span>
                                    </div>

                                    @if (! $canPlay)
                                        @if ($canManage)
                                            <p class="mt-4 flex items-start gap-2 rounded-xl border border-warning-200 bg-warning-50 px-3 py-2 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                                                <x-menu.icon name="warning" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                                <span>{{ trans_choice('online-quiz.manage.need_more_questions', $missingQuestions, ['count' => $missingQuestions]) }}</span>
                                            </p>
                                        @else
                                            <p class="mt-4 flex items-start gap-2 text-sm text-gray-500 dark:text-gray-400">
                                                <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                                <span>{{ __('online-quiz.manage.not_available_yet') }}</span>
                                            </p>
                                        @endif
                                    @endif

                                    <div class="mt-auto flex flex-col gap-2 pt-4 pointer-events-auto">
                                        @if ($canPlay)
                                            <button
                                                type="button"
                                                class="relative z-20 inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:-translate-y-0.5 hover:bg-brand-600 hover:shadow-theme-md"
                                                @click="$dispatch('oq-confirm-launch', { title: @js($subject->title ?? $subject->name), url: @js($launchUrl), subjectId: {{ (int) $subject->id }}, button: $el, meta: @js(array_values(array_filter([$gradeBadge ?: null, $subjectLabel ?: null, strtoupper((string) ($subject->language ?? app()->getLocale())), trans_choice('online-quiz.manage.questions', $questionCount, ['count' => $questionCount])]))) })"
                                            >
                                                <x-menu.icon name="play-circle" class="h-4 w-4" />
                                                {{ __('online-quiz.manage.open_live') }}
                                            </button>
                                        @else
                                            <span class="inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl border border-gray-200 bg-gray-100 px-4 text-sm font-semibold text-gray-400 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-500">
                                                <x-menu.icon name="play-circle" class="h-4 w-4" />
                                                {{ __('online-quiz.manage.open_live') }}
                                            </span>
                                        @endif

                                        @if ($canManage)
                                            <a
                                                href="{{ $questionsUrl }}"
                                                class="inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl border border-gray-200 bg-white/90 px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30"
                                            >
                                                <x-menu.icon name="article" class="h-4 w-4" />
                                                {{ __('online-quiz.manage.open_questions') }}
                                            </a>
                                            <a
                                                href="{{ $reportsUrl }}"
                                                class="inline-flex h-11 w-full whitespace-nowrap items-center justify-center gap-2 rounded-2xl border border-gray-200 bg-white/90 px-4 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:-translate-y-0.5 hover:border-brand-200 hover:text-brand-600 dark:border-gray-700 dark:bg-white/[0.04] dark:text-gray-200 dark:hover:border-brand-500/30"
                                            >
                                                <x-menu.icon name="trending-up" class="h-4 w-4" />
                                                {{ __('online-quiz.manage.open_reports') }}
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </div>

                    @if ($subjects->hasPages())
                        <div class="mt-5 border-t border-gray-100 pt-4 dark:border-gray-800">
                            {{ $subjects->links() }}
                        </div>
                    @endif
                @endif
            </div>
</div>
