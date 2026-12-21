@extends('layouts.app')

@section('content')
    @vite('resources/js/pages/referral-invite.js')

    <div class="dashboard-page">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header block">
                <x-page-header
                    icon="gift"
                    :title="__('referral.title')"
                    :description="__('referral.subtitle')"
                />
            </div>

            <div
                class="dashboard-surface-body"
                x-data="referralShare(@js($inviteUrl), @js(__('referral.share_text')))"
            >
                <h2 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('referral.your_link') }}</h2>

                <div class="mt-3 flex flex-col gap-2 lg:flex-row lg:items-center">
                    <input
                        type="text"
                        readonly
                        x-ref="link"
                        value="{{ $inviteUrl }}"
                        aria-label="{{ __('referral.your_link') }}"
                        class="w-full min-w-0 flex-1 rounded-xl border border-gray-300 bg-gray-50 px-4 py-2.5 font-mono text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                    />

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            x-on:click="copy()"
                            class="inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl bg-brand-500 px-5 text-sm font-semibold text-white transition hover:bg-brand-600 focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 focus-visible:outline-none dark:focus-visible:ring-offset-gray-900"
                        >
                            <x-menu.icon x-show="! copied" name="copy" class="h-4 w-4" aria-hidden="true" />
                            <x-menu.icon x-show="copied" x-cloak name="check" class="h-4 w-4" aria-hidden="true" />
                            <span x-show="! copied">{{ __('referral.copy') }}</span>
                            <span x-show="copied" x-cloak>{{ __('referral.copied') }}</span>
                        </button>

                        <a
                            href="https://t.me/share/url?url={{ urlencode($inviteUrl) }}&text={{ urlencode(__('referral.share_text')) }}"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl border border-gray-300 px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:outline-none dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                        >
                            <x-menu.icon name="telegram" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('referral.share_telegram') }}</span>
                        </a>

                        <button
                            type="button"
                            x-on:click="toggleQr()"
                            x-bind:aria-expanded="qrOpen ? 'true' : 'false'"
                            aria-controls="referral-qr"
                            class="inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl border border-gray-300 px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:outline-none dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                        >
                            <x-menu.icon name="qr-code" class="h-4 w-4" aria-hidden="true" />
                            <span x-text="qrOpen ? @js(__('referral.qr_hide')) : @js(__('referral.qr_show'))">{{ __('referral.qr_show') }}</span>
                        </button>

                        <button
                            type="button"
                            x-show="canShare"
                            x-cloak
                            x-on:click="share()"
                            class="inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl border border-gray-300 px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:outline-none dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                        >
                            <x-menu.icon name="share" class="h-4 w-4" aria-hidden="true" />
                            <span>{{ __('referral.share_more') }}</span>
                        </button>
                    </div>
                </div>

                <p x-show="failed" x-cloak role="status" class="mt-2 text-xs text-warning-700 dark:text-warning-400">
                    {{ __('referral.copy_failed') }}
                </p>

                <div id="referral-qr" x-show="qrOpen" x-cloak class="mt-4">
                    <div class="inline-flex flex-col items-center gap-2 rounded-2xl border border-gray-200 bg-white p-4">
                        <canvas x-ref="qr" width="176" height="176" role="img" aria-label="{{ __('referral.qr_show') }}"></canvas>
                        <p class="max-w-44 text-center text-xs text-gray-600">{{ __('referral.qr_hint') }}</p>
                    </div>
                </div>

                <p class="mt-3 flex items-start gap-2 text-xs text-gray-500 dark:text-gray-400">
                    <x-menu.icon name="clock" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span>{{ __('referral.window_note', ['days' => $windowDays]) }}</span>
                </p>

                <p class="mt-1.5 flex items-start gap-2 text-xs text-gray-500 dark:text-gray-400">
                    <x-menu.icon name="info" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span>{{ __('referral.cap_note', ['per_day' => $capPerDay, 'total' => $capTotal]) }}</span>
                </p>
            </div>

            <div class="dashboard-surface-body pt-0">
                <div class="rounded-2xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="flex items-center gap-2 text-sm font-semibold text-gray-900 dark:text-white">
                            <x-menu.icon name="crown" class="h-4 w-4" aria-hidden="true" />
                            {{ __('referral.progress_title') }}
                        </h2>
                        <span class="text-sm font-semibold text-gray-900 dark:text-white">
                            {{ $milestoneInterval - $toNextMilestone }} / {{ $milestoneInterval }}
                        </span>
                    </div>

                    <div aria-hidden="true" class="mt-3 h-2 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700">
                        <div
                            class="h-full rounded-full bg-brand-500 dark:bg-brand-400"
                            style="width: {{ (int) round((($milestoneInterval - $toNextMilestone) / max(1, $milestoneInterval)) * 100) }}%"
                        ></div>
                    </div>

                    <p class="mt-3 text-xs text-gray-600 dark:text-gray-300">
                        @if ($toNextMilestone === 1)
                            {{ __('referral.progress_done', ['days' => $plusDays]) }}
                        @else
                            {{ __('referral.progress_note', ['count' => $toNextMilestone, 'days' => $plusDays]) }}
                        @endif
                    </p>
                </div>

                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @foreach ([
                        ['label' => __('referral.stats_qualified'), 'value' => $qualifiedCount, 'icon' => 'check'],
                        ['label' => __('referral.stats_pending'), 'value' => $pendingCount, 'icon' => 'hourglass'],
                    ] as $stat)
                        <div class="flex items-center gap-3 rounded-2xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
                            <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-500 dark:bg-gray-700 dark:text-gray-300">
                                <x-menu.icon :name="$stat['icon']" class="h-4 w-4" aria-hidden="true" />
                            </span>
                            <span class="min-w-0">
                                <span class="block text-2xl font-bold text-gray-900 dark:text-white">{{ $stat['value'] }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $stat['label'] }}</span>
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="dashboard-surface-body pt-0">
                <h2 class="flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white">
                    <x-menu.icon name="lightbulb" class="h-4 w-4" aria-hidden="true" />
                    {{ __('referral.how_title') }}
                </h2>
                <ol class="mt-3 space-y-2 text-sm text-gray-600 dark:text-gray-300">
                    <li>1. {{ __('referral.how_1') }}</li>
                    <li>2. {{ __('referral.how_2') }}</li>
                    <li>3. {{ __('referral.how_3', ['features' => $creditFeatures]) }}</li>
                    <li>4. {{ __('referral.how_4', ['interval' => $milestoneInterval, 'days' => $plusDays]) }}</li>
                </ol>
            </div>

            @if ($credits !== [])
                <div class="dashboard-surface-body pt-0">
                    <h2 class="flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white">
                        <x-menu.icon name="gift" class="h-4 w-4" aria-hidden="true" />
                        {{ __('referral.credits_title') }}
                    </h2>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('referral.credits_legend') }}
                    </p>

                    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @foreach ($credits as $feature => $amounts)
                            <div class="flex min-w-0 items-center justify-between gap-3 rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-gray-700 dark:bg-gray-900">
                                <span class="min-w-0 break-words text-sm text-gray-700 dark:text-gray-200">
                                    {{ __('referral.feature.'.$feature) }}
                                </span>
                                <span class="shrink-0 text-sm font-semibold text-gray-900 dark:text-white">
                                    {{ $amounts['remaining'] }} / {{ $amounts['earned'] }}
                                </span>
                            </div>
                        @endforeach
                    </div>
                    
                </div>
            @endif

            <div class="dashboard-surface-body pt-0">
                <h2 class="flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white">
                    <x-menu.icon name="users" class="h-4 w-4" aria-hidden="true" />
                    {{ __('referral.invites_title') }}
                </h2>

                @if ($referrals->isEmpty())
                    <div class="dashboard-empty-state">
                        <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                            <x-menu.icon name="users" class="h-8 w-8" aria-hidden="true" />
                        </div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('referral.no_invites') }}</p>
                    </div>
                @else
                    <ul class="dashboard-list mt-3">
                        @foreach ($referrals as $referral)
                            <li class="dashboard-list-item flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm text-gray-600 dark:text-gray-300">
                                    {{ optional($referral->created_at)->locale(\App\Support\DateLocale::carbon())->translatedFormat('j F Y') }}
                                </span>
                                <span class="flex items-center gap-2 text-sm font-medium text-gray-900 dark:text-white">
                                    <x-menu.icon
                                        :name="match ($referral->status) {
                                            App\Models\Referral::STATUS_QUALIFIED => 'check',
                                            App\Models\Referral::STATUS_PENDING => 'hourglass',
                                            default => 'x',
                                        }"
                                        class="h-3.5 w-3.5 shrink-0"
                                        aria-hidden="true"
                                    />
                                    <span>
                                        {{ __('referral.status.'.$referral->status) }}
                                        @if ($referral->rejected_reason)
                                            <span class="text-xs font-normal text-gray-500 dark:text-gray-400">
                                                — {{ __('referral.reason.'.$referral->rejected_reason) }}
                                            </span>
                                        @endif
                                    </span>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <div class="dashboard-surface-body pt-0 pb-6">
                <h2 class="flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white">
                    <x-menu.icon name="trophy" class="h-4 w-4" aria-hidden="true" />
                    {{ __('referral.rewards_title') }}
                </h2>

                @if ($rewards->isEmpty())
                    <div class="dashboard-empty-state">
                        <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                            <x-menu.icon name="gift" class="h-8 w-8" aria-hidden="true" />
                        </div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('referral.no_rewards') }}</p>
                    </div>
                @else
                    <ul class="dashboard-list mt-3">
                        @foreach ($rewards as $reward)
                            <li class="dashboard-list-item flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm text-gray-600 dark:text-gray-300">
                                    {{ optional($reward->granted_at)->locale(\App\Support\DateLocale::carbon())->translatedFormat('j F Y') }}
                                </span>
                                <span class="flex items-center gap-2 text-sm font-medium text-gray-900 dark:text-white">
                                    <x-menu.icon
                                        :name="$reward->reason === App\Models\ReferralReward::REASON_PLUS_MILESTONE ? 'crown' : 'gift'"
                                        class="h-3.5 w-3.5 shrink-0"
                                        aria-hidden="true"
                                    />
                                    {{ __('referral.reward.'.$reward->reason, ['days' => $reward->days]) }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    </div>
@endsection
