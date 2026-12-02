@props([
    'players' => [],
    'emptyText' => 'Waiting for players',
])

@once
    @push('head')
        @vite('resources/js/components/game-player-lobby.js')
    @endpush
@endonce

<div
    {{ $attributes->merge(['class' => 'game-player-lobby']) }}
    data-player-lobby-root
    x-data="gamePlayerLobby({
        players: @js($players),
        emptyText: @js($emptyText),
    })"
    x-init="init()"
    x-ref="container"
>
    <div
        class="game-player-lobby__grid"
        :style="gridStyle"
        role="list"
        aria-live="polite"
        aria-label="Joined players"
    >
        <template x-if="players.length === 0">
            <div class="game-player-lobby__empty" x-text="emptyText"></div>
        </template>

        <template x-for="player in players" :key="playerKey(player)">
            <article
                class="game-player-lobby__card"
                role="listitem"
                x-transition.opacity.scale.duration.180ms
                :title="player.name || player.nickname || 'Player'"
                @click="$dispatch('player-lobby:select', { player })"
            >
                <span class="game-player-lobby__avatar">
                    <template x-if="player.avatar_url">
                        <img :src="player.avatar_url" :alt="player.name || player.nickname || 'Player'">
                    </template>
                    <template x-if="!player.avatar_url">
                        <span x-text="playerInitials(player)"></span>
                    </template>
                </span>

                <span class="game-player-lobby__name" x-text="player.name || player.nickname || 'Player'"></span>
            </article>
        </template>
    </div>
</div>
