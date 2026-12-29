<section class="dashboard-surface" data-public-rooms aria-labelledby="onlinePublicTitle">
    <div class="dashboard-surface-header block">
        <div class="dashboard-page-header">
            <div class="dashboard-page-heading">
                <span class="dashboard-page-tile" aria-hidden="true">
                    <x-menu.icon name="globe" class="h-6 w-6" />
                </span>
                <div class="dashboard-page-copy">
                    <h2 class="dashboard-page-title" id="onlinePublicTitle">{{ $text('public_title') }}</h2>
                    <p class="dashboard-page-subtitle">{{ $text('public_text') }}</p>
                </div>
            </div>
        </div>
    </div>

    <div class="dashboard-surface-body">
        <div class="og-public__filters" data-public-filters hidden>
            <label>
                <span>{{ $text('filter_mode') }}</span>
                <select data-public-filter="mode">
                    <option value="">{{ $text('filter_any') }}</option>
                    <option value="math">{{ $text('mode_math') }}</option>
                    <option value="subject">{{ $text('mode_subject') }}</option>
                </select>
            </label>
            <label>
                <span>{{ $text('filter_time') }}</span>
                <select data-public-filter="timeLimitSec">
                    <option value="">{{ $text('filter_any') }}</option>
                    @foreach ([60, 180, 300, 600, 0] as $seconds)
                        <option value="{{ $seconds }}">{{ __('online-game.screens.setup.time_'.$seconds) }}</option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>{{ $text('filter_language') }}</span>
                <select data-public-filter="language">
                    <option value="">{{ $text('filter_any') }}</option>
                    @foreach (config('localization.enabled', []) as $code => $language)
                        <option value="{{ $code }}">{{ $language['native'] ?? strtoupper($code) }}</option>
                    @endforeach
                </select>
            </label>
        </div>

        <p class="og-public__state" role="status" data-public-state="loading">{{ $text('public_loading') }}</p>
        <p class="og-public__state" data-public-state="empty" hidden>{{ $text('public_empty') }}</p>
        <p class="og-public__state" data-public-state="none" hidden>{{ $text('public_none') }}</p>
        <p class="og-public__state" role="alert" data-public-state="offline" hidden>{{ $text('public_offline') }}</p>
        <div data-public-state="sign_in_required" hidden>
            <p class="og-public__state">{{ __('online-game.screens.join.public_sign_in') }}</p>
            <a class="og-button og-button--outline" data-press href="{{ route('games.guest-gate.login', ['locale' => app()->getLocale(), 'path' => route('games.online', ['locale' => app()->getLocale()], false)]) }}">
                <x-menu.icon name="login" class="h-4 w-4" aria-hidden="true" />
                <span>{{ __('online-game.screens.join.sign_in') }}</span>
            </a>
        </div>
        @foreach (['rate_limited', 'unauthorized', 'replaced', 'already_in_room', 'public_disabled'] as $refusal)
            <p class="og-public__state" role="alert" data-public-state="{{ $refusal }}" hidden>{{ __('online-game.errors.'.$refusal) }}</p>
        @endforeach
        <ul class="og-public__list" data-public-list></ul>
        <button type="button" class="og-button og-button--quiet" data-public-more hidden>
            <x-menu.icon name="chevron-down" class="h-4 w-4" aria-hidden="true" />
            <span>{{ $text('public_more') }}</span>
        </button>
    </div>

    <template data-public-card>
        <li class="og-public__card">
            <div>
                <p class="og-public__host" data-public-host></p>
                <p class="og-public__meta">
                    <span data-public-subject data-math="{{ $text('public_math') }}"></span>
                    @foreach ([60, 180, 300, 600, 0] as $seconds)
                        <span data-public-time="{{ $seconds }}" hidden>{{ __('online-game.screens.setup.time_'.$seconds) }}</span>
                    @endforeach
                </p>
            </div>
            <a class="og-button og-button--outline" data-public-join data-press href="#">
                <x-menu.icon name="login" class="h-4 w-4" aria-hidden="true" />
                <span>{{ $text('public_join') }}</span>
            </a>
        </li>
    </template>
</section>
