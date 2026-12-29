@php
    $tell = static fn (string $key): string => __('online-game.screens.result.'.$key);
@endphp

<section class="og-result-view" data-view="result" hidden>
    <x-game.result-window
        id="ogResult"
        class="og-result"
        data-part="result"
        eyebrow=""
        teams
        :facts="[
            'right' => ['icon' => 'check', 'label' => $tell('right')],
            'wrong' => ['icon' => 'x', 'label' => $tell('wrong')],
            'time' => ['icon' => 'clock', 'label' => $tell('time')],
        ]"
        :detail-label="$tell('mistakes')"
    >
        <x-slot:art>
            <x-online-game.arena
                class="og-result__arena"
                :live="false"
                sizes="(orientation: landscape) and (max-height: 500px) 35vw, (max-width: 639.98px) 70vw, (min-width: 1440px) 900px, 60vw"
            />
            <x-online-game.watchers />
        </x-slot:art>

        <x-slot:detail>
            <details class="og-mistakes" data-mistakes>
                <summary class="og-mistakes__title">
                    <x-menu.icon name="list" class="h-5 w-5" aria-hidden="true" />
                    <span data-mistakes-title></span>
                    <x-menu.icon name="chevron-down" class="og-mistakes__turn h-5 w-5" aria-hidden="true" />
                </summary>
                <ol class="og-mistakes__list" data-mistakes-list></ol>
            </details>
            <template data-mistake>
                <li class="og-mistake">
                    <p class="og-mistake__deciding" data-mistake-deciding hidden></p>
                    <p class="og-mistake__question" data-mistake-question></p>
                    <img class="og-mistake__picture" data-mistake-picture alt="" loading="lazy" decoding="async" hidden>
                    <p class="og-mistake__answer og-mistake__answer--wrong">
                        <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
                        <span data-mistake-chosen></span>
                    </p>
                    <p class="og-mistake__answer og-mistake__answer--right">
                        <x-menu.icon name="check" class="h-5 w-5" aria-hidden="true" />
                        <span data-mistake-right></span>
                    </p>
                </li>
            </template>
        </x-slot:detail>

        <x-slot:actions>
            <p class="og-result__line" data-rematch-line data-part="private" hidden><span role="status" data-line-text></span><span aria-hidden="true" data-line-time></span></p>
            <button class="game-result__action game-result__action--main" type="button" data-result-main data-part="private">
                <x-menu.icon name="refresh" aria-hidden="true" data-main-icon="again" />
                <x-menu.icon name="check" aria-hidden="true" data-main-icon="accept" hidden />
                <x-menu.icon name="plus" aria-hidden="true" data-main-icon="new" hidden />
                <span data-main-label>{{ $tell('again') }}</span>
            </button>
            <button class="game-result__action" type="button" data-decline data-part="private" hidden>
                <x-menu.icon name="x" aria-hidden="true" />
                <span data-t="screens.result.decline">{{ $tell('decline') }}</span>
            </button>
            <button class="game-result__action" type="button" data-new-game data-part="private">
                <x-menu.icon name="plus" aria-hidden="true" />
                <span data-t="screens.result.new_game">{{ $tell('new_game') }}</span>
            </button>
            <button class="game-result__action" type="button" data-result-leave data-part="private">
                <x-menu.icon name="logout" aria-hidden="true" />
                <span data-t="screens.result.leave">{{ $tell('leave') }}</span>
            </button>
        </x-slot:actions>

        <x-slot:links>
            <button class="game-result__link" type="button" data-report-open data-part="private" hidden>
                <x-menu.icon name="warning" aria-hidden="true" />
                <span data-t="screens.settings.report">{{ __('online-game.screens.settings.report') }}</span>
            </button>
        </x-slot:links>
    </x-game.result-window>
</section>

<form class="og-dialog og-report" data-report-dialog data-part="private" hidden>
    <div class="og-dialog__backdrop" data-report-close aria-hidden="true"></div>
    <div class="og-dialog__panel" role="dialog" aria-modal="true" aria-labelledby="ogReportTitle" aria-describedby="ogReportText" tabindex="-1" data-report-panel>
        <h2 class="og-dialog__title" id="ogReportTitle" data-t="screens.settings.report_title">{{ __('online-game.screens.settings.report_title') }}</h2>
        <p class="og-dialog__text" id="ogReportText" data-t="screens.settings.report_text">{{ __('online-game.screens.settings.report_text') }}</p>
        <fieldset class="og-report__reasons" aria-labelledby="ogReportTitle">
            @foreach (['inappropriate_name', 'inappropriate_behaviour', 'harassment', 'griefing', 'other'] as $reason)
                <label class="og-report__reason">
                    <input type="radio" name="reason" value="{{ $reason }}" @checked($loop->first)>
                    <span data-t="screens.settings.reason_{{ $reason }}">{{ __('online-game.screens.settings.reason_'.$reason) }}</span>
                </label>
            @endforeach
        </fieldset>
        <div class="og-dialog__actions">
            <button type="submit" class="og-dialog__cancel" data-report-send>
                <span data-t="screens.settings.report_send">{{ __('online-game.screens.settings.report_send') }}</span>
            </button>
            <button type="button" class="og-dialog__confirm og-report__cancel" data-report-close>
                <span data-t="screens.settings.report_cancel">{{ __('online-game.screens.settings.report_cancel') }}</span>
            </button>
        </div>
    </div>
</form>
