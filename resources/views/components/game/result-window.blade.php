@props([
    'id',
    'eyebrow',
    'teams' => false,
    'score' => null,
    'facts' => [],
    'detail' => null,
    'detailLabel' => null,
    'art' => null,
    'closeLabel' => null,
    'film' => false,
    'copy' => false,
    'actions',
    'links' => null,
    'offer' => null,
    'notice' => null,
])

<div
    id="{{ $id }}"
    {{ $attributes->class(['game-result', 'game-result--film' => $film]) }}
    data-tone="finished"
    role="dialog"
    aria-modal="true"
    aria-labelledby="{{ $id }}Title"
    aria-describedby="{{ $id }}Message"
    tabindex="-1"
    hidden
>
    @if ($closeLabel)
        <button class="game-result__close" type="button" data-result-close aria-label="{{ $closeLabel }}" title="{{ $closeLabel }}">
            <x-menu.icon name="x" aria-hidden="true" />
        </button>
    @endif

    <div class="game-result__window">
        <div class="game-result__summary">
            @if ($art)
                <div class="game-result__art" aria-hidden="true">{{ $art }}</div>
            @else
                <span class="game-result__trophy" aria-hidden="true"><x-menu.icon name="trophy" /></span>
            @endif
            <p class="game-result__eyebrow" data-result-eyebrow>{{ $eyebrow }}</p>
            <h2 class="game-result__title" id="{{ $id }}Title" data-result-title></h2>
            <p class="game-result__message" id="{{ $id }}Message" data-result-message></p>

            <p class="game-result__badge" data-result-badge hidden>
                <x-menu.icon name="trophy" aria-hidden="true" />
                <span data-result-badge-text></span>
            </p>

            @if ($teams)
                <div class="game-result__teams">
                    @foreach ([1, 2] as $team)
                        <div class="game-result__team game-result__team--{{ $team }}">
                            <strong class="game-result__score" data-result-team-{{ $team }}-score>0</strong>
                            <span class="game-result__team-name" data-result-team-{{ $team }}-name></span>
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($score)
                <div class="game-result__total" data-result-total>
                    <strong class="game-result__total-number" data-result-score>0</strong>
                    <span class="game-result__total-label">{{ $score }}</span>
                </div>
            @endif

            @if ($facts)
                <dl class="game-result__facts" data-result-facts>
                    @foreach ($facts as $key => $fact)
                        <div class="game-result__fact" data-result-fact-item="{{ $key }}">
                            <dt><x-menu.icon :name="$fact['icon']" aria-hidden="true" /><span>{{ $fact['label'] }}</span></dt>
                            <dd data-result-fact="{{ $key }}"></dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </div>

        @if ($detail)
            <div class="game-result__detail" role="region" tabindex="0" aria-label="{{ $detailLabel }}" data-result-detail>{{ $detail }}</div>
        @endif

        <div class="game-result__choices">
            <div class="game-result__actions">
                {{ $actions }}

                @if ($copy)
                    <button class="game-result__action" type="button" data-result-copy data-copied="{{ __('game_shell.link_copied') }}">
                        <x-menu.icon name="copy" aria-hidden="true" />
                        <span data-result-copy-text>{{ __('game_shell.copy_link') }}</span>
                    </button>
                @endif
            </div>

            @if ($links?->isNotEmpty())
                <div class="game-result__links">{{ $links }}</div>
            @endif

            {{ $offer }}
        </div>
    </div>

    @if ($copy)
        <p class="game-result__live" role="status" aria-live="polite" data-result-copy-status></p>
    @endif

    {{ $notice }}
</div>
