@extends('layouts.app')

@php
    use Illuminate\Support\Carbon;

    $reportT = static fn (string $key, array $replace = []) => __("online-quiz.manage.$key", $replace);
    $sessions = collect($report['sessions'] ?? []);
    $selectedSession = is_array($report['selected_session'] ?? null) ? $report['selected_session'] : null;
    $selectedLeaderboard = collect($selectedSession['leaderboard'] ?? []);
    $selectedQuestions = collect($selectedSession['questions'] ?? []);
    $sessionMetrics = is_array($selectedSession['metrics'] ?? null) ? $selectedSession['metrics'] : [];
    $optionLetters = ['A', 'B', 'C', 'D'];

    $perPage = 20;
    $totalSessions = $sessions->count();
    $currentPage = max(1, (int) request()->query('page', 1));
    $lastPage = max(1, (int) ceil(max(1, $totalSessions) / $perPage));
    $currentPage = min($currentPage, $lastPage);
    $paginatedSessions = $sessions->forPage($currentPage, $perPage)->values();

    $locale = app()->getLocale();
    $buildReportsUrl = static function (array $query = []) use ($locale, $subject): string {
        $params = ['locale' => $locale, ...array_filter($query, static fn ($value) => $value !== null && $value !== '')];

        return $subject
            ? route('games.online-quiz.subjects.reports', [...$params, 'subject' => $subject])
            : route('games.online-quiz.reports.index', $params);
    };

    $reportsIndexUrl = $buildReportsUrl([
        'page' => $currentPage > 1 ? $currentPage : null,
    ]);

    $sessionUrl = static function (int $sessionId) use ($buildReportsUrl, $currentPage, $locale, $subject): string {
        $page = $currentPage > 1 ? $currentPage : null;

        return $subject
            ? $buildReportsUrl(['session' => $sessionId, 'page' => $page])
            : route('games.online-quiz.reports.show', array_filter(['locale' => $locale, 'room' => $sessionId, 'page' => $page]));
    };

    $deleteUrl = static fn (int $sessionId): string => route('games.online-quiz.reports.destroy', array_filter([
        'locale' => $locale,
        'room' => $sessionId,
        'subject' => $subject?->getKey(),
        'page' => $currentPage > 1 ? $currentPage : null,
    ]));

    $sessionLabel = static fn (array $session): string => $session['set_name'].' · '.$reportT('report_session_label', ['pin' => $session['room_pin']]);

    [$backHref, $backLabel] = match (true) {
        $subject !== null => [route('games.online-quiz.subjects.show', ['locale' => $locale, 'subject' => $subject]), $reportT('back_to_subject')],
        $selectedSession !== null => [$reportsIndexUrl, $reportT('reports_all_sessions')],
        default => [route('games.online-quiz.hub', ['locale' => $locale]), $reportT('back_to_subjects')],
    };

    $formatDate = static fn ($value) => $value
        ? Carbon::parse($value)->translatedFormat('d M Y, H:i')
        : $reportT('report_not_available');
    $formatPercent = static fn ($value) => number_format((float) $value, 1).'%';
    $secondsSuffix = $reportT('seconds_suffix');
    $formatSeconds = static fn ($value) => number_format((float) $value, 1).' '.$secondsSuffix;

    $deleteIconButton = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-error-200 text-error-600 transition hover:bg-error-50 dark:border-error-500/30 dark:text-error-300 dark:hover:bg-error-500/10';

    $sessionStatusClass = static fn (array $session): string => in_array(($session['status'] ?? ''), ['completed', 'finished'], true)
        ? 'bg-success-100 text-success-700 dark:bg-success-500/10 dark:text-success-300'
        : 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300';

    $averageAccuracy = (float) ($sessionMetrics['average_accuracy'] ?? $selectedSession['average_correct_rate'] ?? 0);
    $averageSpeed = (float) ($sessionMetrics['average_response_seconds'] ?? 0);
    $totalAnswers = (int) ($sessionMetrics['total_answers'] ?? 0);
    $skippedAnswers = (int) ($sessionMetrics['skipped_answers'] ?? 0);
    $completedParticipants = (int) ($sessionMetrics['completed_participants'] ?? 0);
    $engagementRate = (float) ($sessionMetrics['engagement_rate'] ?? 0);

    $pageLinks = collect(range(1, $lastPage))
        ->filter(function (int $page) use ($currentPage, $lastPage): bool {
            return $page === 1
                || $page === $lastPage
                || abs($page - $currentPage) <= 1;
        })
        ->values();

    $pageWindow = [];
    $previousPage = null;

    foreach ($pageLinks as $page) {
        if ($previousPage !== null && $page - $previousPage > 1) {
            $pageWindow[] = 'gap-'.$page;
        }

        $pageWindow[] = $page;
        $previousPage = $page;
    }
@endphp

@section('content')
    @include('partials.form-feedback')

    <div
        class="space-y-6"
        x-data="{
            deleteModalOpen: false,
            deleteAction: '',
            deleteTitle: '',
            openDeleteModal(action, title) {
                this.deleteAction = action;
                this.deleteTitle = title;
                this.deleteModalOpen = true;
            },
            closeDeleteModal() {
                this.deleteModalOpen = false;
            },
        }"
    >
        <x-games.builder-page-header
            :back-href="$backHref"
            :back-label="$backLabel"
            :title="$title"
            :description="$reportT($subject || $selectedSession ? 'reports_description' : 'hosted_reports_description', ['count' => \App\Services\Games\OnlineQuizReportService::MAX_REPORT_SESSIONS])"
            :badge="$reportT('open_reports')"
            badge-icon="game"
        />

        @if ($sessions->isEmpty())
            <section class="rounded-2xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center shadow-theme-xs dark:border-gray-700 dark:bg-gray-900/40">
                <h2 class="text-xl font-semibold text-gray-900 dark:text-white">
                    {{ $reportT('reports_empty_title') }}
                </h2>
                <p class="mx-auto mt-3 max-w-2xl text-sm leading-7 text-gray-500 dark:text-gray-400">
                    {{ $reportT($subject ? 'reports_empty_text' : 'hosted_reports_empty_text') }}
                </p>
            </section>
        @elseif (! $selectedSession)
            <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40 print:break-inside-auto">
                <div class="border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">
                                {{ $reportT('reports_sessions') }}
                            </h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                {{ trans_choice('online-quiz.manage.reports_sessions_count', $totalSessions, ['count' => $totalSessions]) }}
                            </p>
                        </div>
                    </div>
                </div>

                <div class="hidden overflow-x-auto lg:block print:overflow-visible">
                    <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                        <thead class="bg-gray-50 dark:bg-gray-950/40">
                            <tr>
                                <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">#</th>
                                <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_selected_session') }}</th>
                                <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_participants') }}</th>
                                <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_accuracy') }}</th>
                                <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_winner') }}</th>
                                <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('status_label') }}</th>
                                <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400 print:hidden">{{ $reportT('question_actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                            @foreach ($paginatedSessions as $sessionIdx => $session)
                                <tr class="align-top hover:bg-gray-50 dark:hover:bg-white/5">
                                    <td class="whitespace-nowrap px-5 py-4 font-semibold text-gray-900 dark:text-white">
                                        {{ ($currentPage - 1) * $perPage + $sessionIdx + 1 }}
                                    </td>
                                    <td class="px-5 py-4">
                                        <div class="font-semibold text-gray-900 dark:text-white">
                                            {{ $formatDate($session['ended_at'] ?? $session['created_at'] ?? null) }}
                                        </div>
                                        <div class="mt-1 text-xs font-medium text-gray-500 dark:text-gray-400">
                                            {{ $reportT('report_session_label', ['pin' => $session['room_pin']]) }}
                                        </div>
                                        @unless ($subject)
                                            <p class="mt-2 break-words font-semibold text-gray-900 dark:text-white">{{ $session['set_name'] }}</p>
                                        @endunless
                                    </td>
                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700 dark:text-gray-300">
                                        {{ number_format((int) ($session['participant_count'] ?? 0)) }}
                                    </td>
                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700 dark:text-gray-300">
                                        {{ $formatPercent($session['average_correct_rate'] ?? 0) }}
                                    </td>
                                    <td class="px-5 py-4 text-gray-700 dark:text-gray-300">
                                        <span class="block min-w-0 break-words">{{ $session['winner_name'] ?: $reportT('report_not_available') }}</span>
                                    </td>
                                    <td class="px-5 py-4">
                                        <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $sessionStatusClass($session) }}">
                                            {{ $session['status_label'] }}
                                        </span>
                                    </td>
                                    <td class="px-5 py-4 text-right print:hidden">
                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            <a
                                                href="{{ $sessionUrl((int) $session['id']) }}"
                                                class="inline-flex items-center gap-2 rounded-xl border border-brand-200 px-3 py-2 text-sm font-semibold text-brand-700 transition hover:bg-brand-50 dark:border-brand-500/20 dark:text-brand-300 dark:hover:bg-brand-500/10"
                                            >
                                                <x-menu.icon name="bar-chart" class="h-4 w-4" aria-hidden="true" />
                                                {{ __('speed_reading.actions.open') }}
                                            </a>
                                            <button
                                                type="button"
                                                class="{{ $deleteIconButton }}"
                                                aria-label="{{ $reportT('session_delete_action') }}: {{ $sessionLabel($session) }}"
                                                title="{{ $reportT('session_delete_action') }}"
                                                @click="openDeleteModal(@js($deleteUrl((int) $session['id'])), @js($sessionLabel($session)))"
                                            >
                                                <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="divide-y divide-gray-100 dark:divide-gray-800 lg:hidden">
                    @foreach ($paginatedSessions as $sessionIdx => $session)
                        <article class="px-4 py-4 sm:px-5">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <span class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ ($currentPage - 1) * $perPage + $sessionIdx + 1 }}</span>
                                        <span class="min-w-0 break-words text-sm font-semibold text-gray-900 dark:text-white">{{ $formatDate($session['ended_at'] ?? $session['created_at'] ?? null) }}</span>
                                    </div>

                                    <div class="mt-1 text-xs font-medium text-gray-500 dark:text-gray-400">
                                        {{ $reportT('report_session_label', ['pin' => $session['room_pin']]) }}
                                    </div>

                                    @unless ($subject)
                                        <p class="mt-2 break-words text-sm font-semibold text-gray-900 dark:text-white">{{ $session['set_name'] }}</p>
                                    @endunless

                                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                                        <div class="min-w-0">
                                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('reports_participants') }}</dt>
                                            <dd class="mt-0.5 font-semibold text-gray-900 dark:text-white">{{ number_format((int) ($session['participant_count'] ?? 0)) }}</dd>
                                        </div>
                                        <div class="min-w-0">
                                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_accuracy') }}</dt>
                                            <dd class="mt-0.5 font-semibold text-gray-900 dark:text-white">{{ $formatPercent($session['average_correct_rate'] ?? 0) }}</dd>
                                        </div>
                                        <div class="col-span-2 min-w-0">
                                            <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('reports_winner') }}</dt>
                                            <dd class="mt-0.5 break-words font-semibold text-gray-900 dark:text-white">{{ $session['winner_name'] ?: $reportT('report_not_available') }}</dd>
                                        </div>
                                    </dl>

                                    <div class="mt-3">
                                        <span class="inline-flex rounded-full px-3 py-1 text-xs font-semibold {{ $sessionStatusClass($session) }}">
                                            {{ $session['status_label'] }}
                                        </span>
                                    </div>
                                </div>

                                <div class="flex shrink-0 flex-col gap-2 print:hidden">
                                    <a
                                        href="{{ $sessionUrl((int) $session['id']) }}"
                                        class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-brand-200 text-brand-700 transition hover:bg-brand-50 dark:border-brand-500/20 dark:text-brand-300 dark:hover:bg-brand-500/10"
                                        aria-label="{{ __('speed_reading.actions.open') }}: {{ $sessionLabel($session) }}"
                                        title="{{ __('speed_reading.actions.open') }}"
                                    >
                                        <x-menu.icon name="bar-chart" class="h-4 w-4" aria-hidden="true" />
                                    </a>
                                    <button
                                        type="button"
                                        class="{{ $deleteIconButton }}"
                                        aria-label="{{ $reportT('session_delete_action') }}: {{ $sessionLabel($session) }}"
                                        title="{{ $reportT('session_delete_action') }}"
                                        @click="openDeleteModal(@js($deleteUrl((int) $session['id'])), @js($sessionLabel($session)))"
                                    >
                                        <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                                    </button>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>

                @if ($lastPage > 1)
                    @php
                        $pageControl = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-sm font-semibold transition focus:outline-none focus:ring-4 focus:ring-brand-500/15';
                        $arrowControl = 'inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border text-sm font-semibold transition focus:outline-none focus:ring-4 focus:ring-brand-500/15';
                        $pageIdle = 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/[0.04]';
                        $arrowIdle = 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]';
                        $pageMuted = 'border-gray-200 bg-white text-gray-300 dark:border-gray-800 dark:bg-white/[0.02] dark:text-gray-600';
                        $pageActive = 'bg-brand-500 text-white shadow-theme-xs';
                    @endphp
                    <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800 print:hidden">
                        <nav class="flex justify-center" role="navigation" aria-label="{{ __('online-quiz.live.sessions_pagination') }}">
                            <ul class="flex flex-wrap items-center justify-center gap-2">
                                <li>
                                    @if ($currentPage === 1)
                                        <span class="{{ $arrowControl }} {{ $pageMuted }}" aria-hidden="true">
                                            <x-menu.icon name="arrow-left" class="h-4 w-4" />
                                        </span>
                                    @else
                                        <a
                                            href="{{ $buildReportsUrl(['page' => $currentPage > 2 ? $currentPage - 1 : null]) }}"
                                            rel="prev"
                                            class="{{ $arrowControl }} {{ $arrowIdle }}"
                                            aria-label="{{ __('pagination.previous') }}"
                                        >
                                            <x-menu.icon name="arrow-left" class="h-4 w-4" aria-hidden="true" />
                                        </a>
                                    @endif
                                </li>

                                @foreach ($pageWindow as $item)
                                    <li>
                                        @if (is_string($item))
                                            <span class="{{ $pageControl }} text-gray-700 dark:text-gray-200" aria-hidden="true">...</span>
                                        @elseif ((int) $item === $currentPage)
                                            <span class="{{ $pageControl }} {{ $pageActive }}" aria-current="page"><span class="sr-only">{{ __('pagination.page', ['page' => (int) $item]) }}</span><span aria-hidden="true">{{ (int) $item }}</span></span>
                                        @else
                                            <a
                                            href="{{ $buildReportsUrl(['page' => (int) $item > 1 ? (int) $item : null]) }}"
                                            class="{{ $pageControl }} {{ $pageIdle }}"
                                            aria-label="{{ __('pagination.page', ['page' => (int) $item]) }}"
                                            >
                                                {{ (int) $item }}
                                            </a>
                                        @endif
                                    </li>
                                @endforeach

                                <li>
                                    @if ($currentPage < $lastPage)
                                        <a
                                            href="{{ $buildReportsUrl(['page' => $currentPage + 1]) }}"
                                            rel="next"
                                            class="{{ $arrowControl }} {{ $arrowIdle }}"
                                            aria-label="{{ __('pagination.next') }}"
                                        >
                                            <x-menu.icon name="arrow-right" class="h-4 w-4" aria-hidden="true" />
                                        </a>
                                    @else
                                        <span class="{{ $arrowControl }} {{ $pageMuted }}" aria-hidden="true">
                                            <x-menu.icon name="arrow-right" class="h-4 w-4" />
                                        </span>
                                    @endif
                                </li>
                            </ul>
                        </nav>
                    </div>
                @endif
            </section>
        @else
            <div class="flex flex-col gap-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <a
                        href="{{ $reportsIndexUrl }}"
                        class="inline-flex items-center gap-2 rounded-xl border border-gray-200 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-theme-xs transition hover:border-brand-200 hover:text-brand-700 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-200 dark:hover:border-brand-500/30 dark:hover:text-brand-300 print:hidden"
                    >
                        <x-menu.icon name="chevron-left" class="h-5 w-5" aria-hidden="true" />
                        {{ $reportT('reports_all_sessions') }}
                    </a>

                    <div class="flex flex-wrap items-center gap-3">
                        <div class="text-sm text-gray-500 dark:text-gray-400">
                            {{ $reportT('report_session_label', ['pin' => $selectedSession['room_pin']]) }}
                        </div>
                        <button
                            type="button"
                            class="inline-flex min-h-10 items-center gap-2 rounded-xl border border-error-200 px-4 py-2 text-sm font-semibold text-error-600 transition hover:bg-error-50 dark:border-error-500/30 dark:text-error-300 dark:hover:bg-error-500/10 print:hidden"
                            @click="openDeleteModal(@js($deleteUrl((int) $selectedSession['id'])), @js($sessionLabel($selectedSession)))"
                        >
                            <x-menu.icon name="trash-can" class="h-4 w-4" aria-hidden="true" />
                            {{ $reportT('session_delete_action') }}
                        </button>
                    </div>
                </div>

                <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-5">
                    <article class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_selected_session') }}</p>
                        <h2 class="mt-3 text-lg font-semibold text-gray-900 dark:text-white">{{ $formatDate($selectedSession['ended_at'] ?? $selectedSession['created_at'] ?? null) }}</h2>
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $selectedSession['status_label'] }}</p>
                    </article>

                    <article class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_participants') }}</p>
                        <h2 class="mt-3 text-2xl font-semibold text-gray-900 dark:text-white">{{ number_format((int) ($selectedSession['participant_count'] ?? 0)) }}</h2>
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $reportT('reports_completed') }}: {{ number_format($completedParticipants) }}</p>
                    </article>

                    <article class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_accuracy') }}</p>
                        <h2 class="mt-3 text-2xl font-semibold text-gray-900 dark:text-white">{{ $formatPercent($averageAccuracy) }}</h2>
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $reportT('reports_engagement') }}: {{ $formatPercent($engagementRate) }}</p>
                    </article>

                    <article class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_speed') }}</p>
                        <h2 class="mt-3 text-2xl font-semibold text-gray-900 dark:text-white">{{ $formatSeconds($averageSpeed) }}</h2>
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $reportT('reports_total_answers') }}: {{ number_format($totalAnswers) }}</p>
                    </article>

                    <article class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_unanswered') }}</p>
                        <h2 class="mt-3 text-2xl font-semibold text-gray-900 dark:text-white">{{ number_format($skippedAnswers) }}</h2>
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ $reportT('questions', ['count' => $selectedSession['total_questions'] ?? 0]) }}</p>
                    </article>
                </section>

                <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40 print:break-inside-auto">
                    <div class="border-b border-gray-100 px-5 py-4 dark:border-gray-800">
                        <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ $reportT('reports_participant_analytics') }}</h2>
                    </div>

                    <div class="hidden overflow-x-auto lg:block print:overflow-visible">
                        <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                            <thead class="bg-gray-50 dark:bg-gray-950/40">
                                <tr>
                                    <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_rank') }}</th>
                                    <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('join_name') }}</th>
                                    <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_total_answers') }}</th>
                                    <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_correct_answers') }}</th>
                                    <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_accuracy') }}</th>
                                    <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_speed') }}</th>
                                    <th scope="col" class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-[0.14em] text-gray-500 dark:text-gray-400">{{ $reportT('points') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                                @foreach ($selectedLeaderboard as $player)
                                    <tr class="hover:bg-gray-50 dark:hover:bg-white/5">
                                        <td class="whitespace-nowrap px-5 py-4 font-semibold text-gray-900 dark:text-white">
                                            #{{ (int) ($player['rank_position'] ?? 0) }}
                                        </td>
                                        <td class="px-5 py-4 font-medium text-gray-900 dark:text-white">
                                            <span class="block min-w-0 break-words">{{ $player['nickname'] }}</span>
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 text-gray-700 dark:text-gray-300">
                                            {{ number_format((int) ($player['answer_count'] ?? 0)) }}
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 text-gray-700 dark:text-gray-300">
                                            {{ number_format((int) ($player['correct_count'] ?? 0)) }}
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 text-gray-700 dark:text-gray-300">
                                            {{ $formatPercent($player['accuracy_rate'] ?? 0) }}
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 text-gray-700 dark:text-gray-300">
                                            {{ $formatSeconds($player['avg_response_seconds'] ?? 0) }}
                                        </td>
                                        <td class="whitespace-nowrap px-5 py-4 font-semibold text-gray-900 dark:text-white">
                                            {{ number_format((int) ($player['score'] ?? 0)) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="divide-y divide-gray-100 dark:divide-gray-800 lg:hidden">
                        @foreach ($selectedLeaderboard as $player)
                            <article class="px-4 py-4 sm:px-5">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-2">
                                            <span class="shrink-0 text-sm font-semibold text-gray-500 dark:text-gray-400">#{{ (int) ($player['rank_position'] ?? 0) }}</span>
                                            <span class="min-w-0 break-words text-sm font-semibold text-gray-900 dark:text-white">{{ $player['nickname'] }}</span>
                                        </div>

                                        <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                                            <div class="min-w-0">
                                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('reports_total_answers') }}</dt>
                                                <dd class="mt-0.5 font-semibold text-gray-900 dark:text-white">{{ number_format((int) ($player['answer_count'] ?? 0)) }}</dd>
                                            </div>
                                            <div class="min-w-0">
                                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('reports_correct_answers') }}</dt>
                                                <dd class="mt-0.5 font-semibold text-gray-900 dark:text-white">{{ number_format((int) ($player['correct_count'] ?? 0)) }}</dd>
                                            </div>
                                            <div class="min-w-0">
                                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_accuracy') }}</dt>
                                                <dd class="mt-0.5 font-semibold text-gray-900 dark:text-white">{{ $formatPercent($player['accuracy_rate'] ?? 0) }}</dd>
                                            </div>
                                            <div class="min-w-0">
                                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_speed') }}</dt>
                                                <dd class="mt-0.5 font-semibold text-gray-900 dark:text-white">{{ $formatSeconds($player['avg_response_seconds'] ?? 0) }}</dd>
                                            </div>
                                        </dl>
                                    </div>

                                    <div class="shrink-0 text-right">
                                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $reportT('points') }}</div>
                                        <div class="mt-0.5 text-lg font-semibold text-gray-900 dark:text-white">{{ number_format((int) ($player['score'] ?? 0)) }}</div>
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>

                <section class="grid gap-4 print:break-inside-auto">
                    @foreach ($selectedQuestions as $question)
                        @php
                            $answeredCount = max(0, (int) ($question['answered_count'] ?? 0));
                            $optionSlots = max(2, min(4, count(array_filter(
                                (array) ($question['options'] ?? []),
                                fn ($label) => trim((string) $label) !== '',
                            )) ?: 4));
                            $optionCounts = collect($question['option_counts'] ?? [])
                                ->pad($optionSlots, 0)
                                ->take($optionSlots)
                                ->values();
                        @endphp
                        <article class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-gray-900/40 print:break-inside-auto">
                            <div class="flex flex-wrap items-start justify-between gap-4">
                                <div class="min-w-0 max-w-4xl break-words">
                                    <p class="text-xs font-semibold text-gray-500 dark:text-gray-400">
                                        {{ $reportT('question_label', ['number' => (int) ($question['question_index'] ?? 0) + 1]) }}
                                    </p>
                                    <h3 class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">
                                        {{ $question['question_text'] }}
                                    </h3>
                                </div>

                                <div class="inline-flex items-center rounded-full bg-success-100 px-4 py-2 text-sm font-semibold text-success-700 dark:bg-success-500/10 dark:text-success-300">
                                    {{ $optionLetters[(int) ($question['correct_option'] ?? 0)] ?? '?' }}
                                </div>
                            </div>

                            <div class="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-gray-800 dark:bg-gray-950/40">
                                    <div class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_total_answers') }}</div>
                                    <div class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ number_format($answeredCount) }}</div>
                                </div>
                                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-gray-800 dark:bg-gray-950/40">
                                    <div class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_correct_answers') }}</div>
                                    <div class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ number_format((int) ($question['correct_count'] ?? 0)) }}</div>
                                </div>
                                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-gray-800 dark:bg-gray-950/40">
                                    <div class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_unanswered') }}</div>
                                    <div class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ number_format((int) ($question['timeout_count'] ?? 0)) }}</div>
                                </div>
                                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-gray-800 dark:bg-gray-950/40">
                                    <div class="text-xs font-semibold text-gray-500 dark:text-gray-400">{{ $reportT('reports_average_speed') }}</div>
                                    <div class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $formatSeconds($question['average_response_seconds'] ?? 0) }}</div>
                                </div>
                            </div>

                            <div class="mt-5 grid gap-3 xl:grid-cols-2">
                                @foreach ($optionCounts as $optionIndex => $count)
                                    @php
                                        $isCorrect = (int) ($question['correct_option'] ?? -1) === $optionIndex;
                                        $percent = $answeredCount > 0 ? round(((int) $count / $answeredCount) * 100, 1) : 0;
                                        $barClass = $isCorrect
                                            ? 'bg-success-500'
                                            : 'bg-brand-500';
                                    @endphp
                                    <div class="rounded-xl border border-gray-200 px-4 py-4 dark:border-gray-800">
                                        <div class="flex items-center justify-between gap-3">
                                            <div class="min-w-0">
                                                <div class="flex items-center gap-2">
                                                    <span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-gray-100 text-sm font-semibold text-gray-700 dark:bg-white/10 dark:text-gray-200">
                                                        {{ $optionLetters[$optionIndex] ?? '?' }}
                                                    </span>
                                                    <span class="truncate text-sm font-medium text-gray-900 dark:text-white">
                                                        {{ $question['options'][$optionIndex] ?? $reportT('report_not_available') }}
                                                    </span>
                                                </div>
                                                @if ($isCorrect)
                                                    <div class="mt-2 text-xs font-semibold text-success-600 dark:text-success-300">
                                                        {{ $reportT('question_answer') }}
                                                    </div>
                                                @endif
                                            </div>

                                            <div class="text-right">
                                                <div class="text-lg font-semibold text-gray-900 dark:text-white">{{ number_format((int) $count) }}</div>
                                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $percent }}%</div>
                                            </div>
                                        </div>

                                        <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100 dark:bg-white/10">
                                            <div class="h-full rounded-full {{ $barClass }}" style="width: {{ max(0, min(100, (float) $percent)) }}%;"></div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <div class="mt-5 grid gap-3 xl:grid-cols-2">
                                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-4 dark:border-gray-800 dark:bg-gray-950/40">
                                    <div class="text-xs font-semibold text-gray-500 dark:text-gray-400">
                                        {{ $reportT('reports_wrong_players') }}
                                    </div>
                                    <p class="mt-3 min-w-0 break-words text-sm leading-7 text-gray-700 dark:text-gray-300">
                                        @if (! empty($question['wrong_players']))
                                            {{ collect($question['wrong_players'])->map(fn (array $player) => $player['nickname'].' ('.($optionLetters[(int) ($player['selected_option'] ?? -1)] ?? '?').')')->join(', ') }}
                                        @else
                                            {{ $reportT('report_not_available') }}
                                        @endif
                                    </p>
                                </div>

                                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-4 dark:border-gray-800 dark:bg-gray-950/40">
                                    <div class="text-xs font-semibold text-gray-500 dark:text-gray-400">
                                        {{ $reportT('reports_timeout_players') }}
                                    </div>
                                    <p class="mt-3 min-w-0 break-words text-sm leading-7 text-gray-700 dark:text-gray-300">
                                        @if (! empty($question['timeout_players']))
                                            {{ collect($question['timeout_players'])->join(', ') }}
                                        @else
                                            {{ $reportT('report_not_available') }}
                                        @endif
                                    </p>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </section>
            </div>
        @endif

        @if ($sessions->isNotEmpty())
            @include('pages.games.partials.hub-delete-modal', [
                'titleId' => 'delete-session-modal-title',
                'modalTitle' => $reportT('session_delete_title'),
                'modalDescription' => $reportT('session_delete_text'),
                'confirmLabel' => $reportT('delete'),
            ])
        @endif
    </div>
@endsection
