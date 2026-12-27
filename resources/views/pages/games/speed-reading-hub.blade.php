@extends('layouts.app')

@section('content')
    @php
        $hubUrl = route('games.speed-reading.hub', ['locale' => $locale]);

        $fieldClass = 'h-11 w-full rounded-xl border border-gray-200 bg-white px-4 text-base sm:text-sm text-gray-800 outline-hidden transition placeholder:text-gray-400 focus:border-brand-300 focus:ring-3 focus:ring-brand-500/10 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90';
        $buttonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-transparent dark:text-gray-300 dark:hover:bg-white/5';
        $brandButtonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-xs transition hover:bg-brand-600';

        $scopePublic = \App\Services\Reading\ReadingPassageService::SCOPE_PUBLIC;
        $scopeMine = \App\Services\Reading\ReadingPassageService::SCOPE_MINE;
        $tabQuery = $tab === $scopeMine ? ['tab' => $tab] : [];

        $appliedFilters = array_filter([
            'q' => $search,
            'language' => $language,
            'grade' => $grade,
        ], fn ($value): bool => trim((string) $value) !== '');

        $tabs = [[
            'key' => $scopePublic,
            'label' => __('games.public_label'),
            'icon' => 'shield-check',
            'url' => route('games.speed-reading.hub', ['locale' => $locale, ...$appliedFilters]),
            'active' => $tab === $scopePublic,
        ]];

        if (auth()->check()) {
            $tabs[] = [
                'key' => $scopeMine,
                'label' => __('speed_reading.filters.mine'),
                'icon' => 'user-profile',
                'url' => route('games.speed-reading.hub', ['locale' => $locale, 'tab' => $scopeMine, ...$appliedFilters]),
                'active' => $tab === $scopeMine,
            ];
        }

        $languageNames = collect(\App\Support\ContentLanguages::all())
            ->keyBy('code')
            ->map(fn (array $entry): string => (string) $entry['native'])
            ->all();

        $languageChoices = collect(\App\Support\ContentLanguages::all())
            ->map(fn (array $entry): array => [
                'code' => (string) $entry['code'],
                'name' => (string) $entry['native'],
                'english' => (string) ($entry['english'] ?? ''),
            ])
            ->values()
            ->all();

        $gradeNames = collect($grades)->pluck('name', 'id')->all();
    @endphp

    @include('partials.form-feedback')

    @php
        $deleteQuery = array_filter([
            'tab' => $tab === $scopeMine ? $tab : null,
            'page' => request()->query('page'),
            'q' => $search,
            'language' => $language,
            'grade' => $grade,
        ], fn ($value): bool => is_scalar($value) && trim((string) $value) !== '');
    @endphp

    <div
        class="dashboard-page"
        x-data="{
            deleteOpen: false,
            deleteTitle: '',
            openDelete(detail) {
                this.deleteTitle = detail?.title ?? '';
                $refs.deleteForm.setAttribute('action', detail?.url ?? '');
                this.deleteOpen = true;
            },
        }"
        x-on:open-passage-delete.window="openDelete($event.detail)"
    >
        <section class="dashboard-surface dashboard-surface--viewport">
            <div class="dashboard-surface-header block">
                <div class="dashboard-header-bar">
                    @include('pages.games.partials.hub-header', [
                        'title' => __('speed_reading.hub_title'),
                        'description' => __('speed_reading.hub_description'),
                    ])

                    @if (count($tabs) > 1)
                        {{-- Links, not an ARIA tablist: each tab loads its own page of
                             passages, so there is no panel to control. --}}
                        <x-ui.tabs
                            state=""
                            :items="$tabs"
                            :aria-label="__('speed_reading.filters.tabs_label')"
                        />
                    @endif

                    @auth
                        <div class="dashboard-page-actions">
                            {{-- Both routes sit in the header's action cell: a second row
                                 under the title left a band of empty page beside it. --}}
                            <a
                                href="{{ route('games.speed-reading.history', ['locale' => $locale]) }}"
                                class="inline-flex min-h-10 min-w-0 items-center justify-center gap-2 rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40 active:bg-gray-100 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5 dark:active:bg-white/10 sm:px-4"
                            >
                                <x-menu.icon name="clock" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="text-center leading-tight">{{ __('speed_reading.actions.history_short') }}</span>
                            </a>

                            @include('pages.games.partials.hub-create-action', [
                                'createUrl' => route('games.speed-reading.create', ['locale' => $locale]),
                                'createLabel' => __('speed_reading.actions.new_passage'),
                                'createGate' => null,
                                'createClass' => '',
                            ])
                        </div>
                    @endauth
                </div>

                <form
                    method="GET"
                    action="{{ $hubUrl }}"
                    class="mt-4 grid grid-cols-1 gap-3 rounded-2xl bg-gray-50 p-3 dark:bg-white/[0.03] sm:grid-cols-2 sm:p-4 lg:flex lg:flex-nowrap lg:items-end"
                    x-data="gameHubFilter({
                        grades: @js($grades),
                        subjects: [],
                        languages: @js($languageChoices),
                        grade: @js((string) $grade),
                        subject: '',
                        language: @js((string) $language),
                        allowGradeOther: false,
                        hasApplied: @js($appliedFilters !== []),
                        clearUrl: @js(route('games.speed-reading.hub', ['locale' => $locale, ...$tabQuery])),
                        labels: {
                            allGrades: @js(__('speed_reading.filters.all_grades')),
                            allLanguages: @js(__('speed_reading.filters.all_languages')),
                        },
                    })"
                >
                    @if ($tabQuery !== [])
                        <input type="hidden" name="tab" value="{{ $tab }}">
                    @endif

                    <input type="hidden" name="grade" :value="grade">
                    <input type="hidden" name="language" :value="language">

                    <div class="min-w-0 sm:col-span-2 lg:flex-1">
                        <label class="sr-only" for="passage-search">{{ __('speed_reading.actions.search') }}</label>
                        <input
                            id="passage-search"
                            type="search"
                            name="q"
                            value="{{ $search }}"
                            class="{{ $fieldClass }}"
                            placeholder="{{ __('speed_reading.filters.search_placeholder') }}"
                        >
                    </div>

                    <div class="grid min-w-0 gap-3 sm:col-span-2 sm:grid-cols-2 lg:w-96 lg:shrink-0">
                        @include('pages.games.partials.hub-filter-pickers', ['fields' => [
                            ['key' => 'grade', 'icon' => 'layer-group', 'label' => __('speed_reading.fields.grade')],
                            ['key' => 'language', 'icon' => 'sparkles', 'label' => __('speed_reading.fields.language')],
                        ]])
                    </div>

                    <div class="flex flex-wrap items-center gap-2 sm:col-span-2 lg:shrink-0">
                        <button type="submit" class="{{ $brandButtonClass }}">
                            <x-menu.icon name="search" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.actions.search') }}
                        </button>

                        @if ($appliedFilters !== [])
                            <a href="{{ route('games.speed-reading.hub', ['locale' => $locale, ...$tabQuery]) }}" class="{{ $buttonClass }}">
                                <x-menu.icon name="x" class="h-4 w-4" aria-hidden="true" />
                                {{ __('speed_reading.filters.clear') }}
                            </a>
                        @endif
                    </div>
                </form>

                @if ($appliedFilters !== [])
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        @foreach ($appliedFilters as $field => $value)
                            @php
                                $remaining = $appliedFilters;
                                unset($remaining[$field]);
                                $chipLabel = match ($field) {
                                    'language' => $languageNames[$value] ?? strtoupper((string) $value),
                                    'grade' => $gradeNames[$value] ?? (string) $value,
                                    default => (string) $value,
                                };
                            @endphp
                            <a
                                href="{{ route('games.speed-reading.hub', ['locale' => $locale, ...$tabQuery, ...$remaining]) }}"
                                class="inline-flex min-h-10 items-center gap-1.5 rounded-full bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 transition hover:bg-gray-200 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                            >
                                <span class="max-w-[12rem] truncate">{{ $chipLabel }}</span>
                                <x-menu.icon name="x" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                            </a>
                        @endforeach
                    </div>
                @endif
            </div>

            @if ($passages->isEmpty())
                <div class="dashboard-empty-state">
                    <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-50 dark:bg-brand-500/10">
                        <x-menu.icon :name="$appliedFilters !== [] ? 'filter' : 'book-open'" class="h-7 w-7 text-brand-500" aria-hidden="true" />
                    </div>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white/90">
                        {{ $appliedFilters !== [] ? __('speed_reading.list.empty_filtered_title') : ($tab === \App\Services\Reading\ReadingPassageService::SCOPE_MINE ? __('speed_reading.list.empty_mine_title') : __('speed_reading.list.empty_title')) }}
                    </h2>
                    <p class="mt-2 max-w-md text-sm text-gray-600 dark:text-gray-400">
                        {{ $appliedFilters !== [] ? __('speed_reading.list.empty_filtered') : ($tab === \App\Services\Reading\ReadingPassageService::SCOPE_MINE ? __('speed_reading.list.empty_mine') : __('speed_reading.list.empty')) }}
                    </p>

                    @if ($appliedFilters !== [])
                        <a href="{{ route('games.speed-reading.hub', ['locale' => $locale, ...$tabQuery]) }}" class="{{ $buttonClass }} mt-5">
                            <x-menu.icon name="refresh" class="h-4 w-4" aria-hidden="true" />
                            {{ __('speed_reading.filters.clear') }}
                        </a>
                    @else
                        @auth
                            <a href="{{ route('games.speed-reading.create', ['locale' => $locale]) }}" class="{{ $brandButtonClass }} mt-5">
                                <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                {{ __('speed_reading.actions.new_passage') }}
                            </a>
                        @else
                            <a href="{{ route('games.guest-gate.login', ['locale' => $locale, 'path' => route('games.speed-reading.hub', ['locale' => $locale], false)]) }}" class="{{ $brandButtonClass }} mt-5">
                                <x-menu.icon name="user-profile" class="h-4 w-4" aria-hidden="true" />
                                {{ __('auth.sign_in') }}
                            </a>
                        @endauth
                    @endif
                </div>
            @else
                <div class="dashboard-surface-body">
                    <div class="grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                        @foreach ($passages as $passage)
                            @include('pages.games.partials.speed-reading-passage-card', [
                                'passage' => $passage,
                                'locale' => $locale,
                                'languageNames' => $languageNames,
                                'cardImage' => $cardImages[$passage->public_id] ?? \App\Services\Reading\ReadingPassageService::catalogImageUrl(),
                                'playsCount' => $playCounts[$passage->public_id] ?? 0,
                            ])
                        @endforeach
                    </div>
                </div>

                @if ($passages->hasPages())
                    <div class="border-t border-gray-100 px-5 py-4 dark:border-gray-800">
                        {{ $passages->links() }}
                    </div>
                @endif
            @endif

        </section>

        @auth
            <form method="POST" action="" x-ref="deleteForm" class="hidden">
                @csrf
                @method('DELETE')
                @foreach ($deleteQuery as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
            </form>

            <x-ui.confirm-modal
                open="deleteOpen"
                cancel="deleteOpen = false"
                :title="__('speed_reading.delete_confirm_title')"
                :description="__('speed_reading.delete_confirm_body')"
                title-id="speed-reading-hub-delete-modal-title"
            >
                <p class="font-medium text-gray-900 dark:text-white/90" x-show="deleteTitle !== ''" x-text="deleteTitle"></p>

                <x-slot:actions>
                    <button type="button" class="{{ $buttonClass }}" data-modal-cancel x-on:click="deleteOpen = false">
                        {{ __('speed_reading.actions.cancel') }}
                    </button>
                    <button type="button" class="{{ $brandButtonClass }} bg-error-500 hover:bg-error-600" x-on:click="$refs.deleteForm.submit()">
                        {{ __('speed_reading.actions.delete') }}
                    </button>
                </x-slot:actions>
            </x-ui.confirm-modal>
        @endauth
    </div>
@endsection
