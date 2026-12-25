@props([
    'id',
    'eyebrow',
    'teams' => false,
    'actions',
    'links' => null,
    'offer' => null,
    'notice' => null,
])

<div
    id="{{ $id }}"
    {{ $attributes->class(['game-result']) }}
    data-tone="finished"
    role="dialog"
    aria-modal="true"
    aria-labelledby="{{ $id }}Title"
    aria-describedby="{{ $id }}Message"
    tabindex="-1"
    hidden
>
    <div class="game-result__window">
        <div class="game-result__summary">
            <span class="game-result__trophy" aria-hidden="true"><x-menu.icon name="trophy" /></span>
            <p class="game-result__eyebrow" data-result-eyebrow>{{ $eyebrow }}</p>
            <h2 class="game-result__title" id="{{ $id }}Title" data-result-title></h2>
            <p class="game-result__message" id="{{ $id }}Message" data-result-message></p>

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
        </div>

        <div class="game-result__choices">
            <div class="game-result__actions">{{ $actions }}</div>

            @if ($links?->isNotEmpty())
                <div class="game-result__links">{{ $links }}</div>
            @endif

            {{ $offer }}
        </div>
    </div>

    {{ $notice }}
</div>
