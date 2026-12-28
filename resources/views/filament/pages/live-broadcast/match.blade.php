<x-filament::section
    icon="heroicon-o-users"
    class="admin-live-match admin-live-watch"
    x-bind:data-stale="$store.liveConnection?.problem ? 'yes' : null"
>
    <x-slot name="heading">{{ __('admin.live_broadcast.match.title') }}</x-slot>
    <x-slot name="afterHeader">
        @include('filament.pages.live-broadcast.stale')
    </x-slot>

    <div class="admin-live-match__body">
        <div wire:key="live-situation" class="admin-live-situation admin-live-situation--{{ $tone }}">
            <div role="status">
                <p id="live-match-state" class="admin-live-situation__title admin-live-heading" tabindex="-1">{{ __('admin.live_broadcast.match.situations.'.$situation.'.title') }}</p>
                @if ($names !== null)
                    <p class="admin-live-situation__names" dir="auto">{{ $names }}</p>
                @elseif ($hasMatch && $situation !== 'gone')
                    <p>{{ __('admin.live_broadcast.match.names_unknown') }}</p>
                @endif
                <p>
                    @if ($sees !== null)
                        {{ __('admin.live_broadcast.match.sees.'.$sees) }}
                    @endif
                    {{ $help }}
                </p>
                @if ($isUnconfirmed)
                    <p><strong>{{ __('admin.live_broadcast.notices.not_confirmed_title') }}.</strong> {{ __('admin.live_broadcast.notices.not_confirmed_body') }}</p>
                @endif
            </div>

            @if ($hasMatch)
                <div class="admin-live-situation__actions">
                    @if ($isElsewhere && ! in_array($situation, ['gone', 'game_unreachable'], true))
                        <x-filament::button color="gray" icon="heroicon-o-eye" wire:click="chooseRoom('{{ $chosenRoom }}')">
                            {{ __('admin.live_broadcast.match.see_chosen') }}
                        </x-filament::button>
                    @endif
                    {{ $takeOffAir }}
                    <p id="live-take-off-help" class="admin-live-key__status">{{ __('admin.live_broadcast.match.'.($isHidden ? 'take_off_help_hidden' : 'take_off_help')) }}</p>
                </div>
            @endif
        </div>

        @if ($silent)
            <p wire:key="live-game-silent" class="admin-live-note admin-live-note--warning" role="alert">{{ __('admin.live_broadcast.match.silent') }}</p>
        @endif

        @if ($isMatchFirst || $match === null)
            @include('filament.pages.live-broadcast.notice')
        @endif

        @if ($isMatchFirst)
            @include('filament.pages.live-broadcast.found')
        @endif

        <div class="admin-live-choose" wire:key="live-choose">
            <h3 class="admin-live-subheading">{{ __('admin.live_broadcast.match.'.($hasMatch ? 'choose_other' : 'choose')) }}</h3>

            <div class="admin-live-choose__ways">
                <div>
                    <p class="admin-live-key__label">{{ __('admin.live_broadcast.match.own_rooms') }}</p>
                    @if ($rooms === null)
                        <p class="admin-live-key__status">{{ __('admin.live_broadcast.match.rooms_unknown') }}</p>
                    @elseif ($rooms === [])
                        <p class="admin-live-key__status">{{ __('admin.live_broadcast.match.no_rooms') }}</p>
                    @else
                        <ul class="admin-live-rooms">
                            @foreach ($rooms as $room)
                                <li wire:key="live-room-{{ $room['room'] }}">
                                    <button
                                        type="button"
                                        class="admin-live-room"
                                        aria-pressed="{{ ($match['room'] ?? null) === $room['room'] ? 'true' : 'false' }}"
                                        wire:click="chooseRoom('{{ $room['room'] }}')"
                                        wire:loading.attr="aria-busy"
                                        wire:target="chooseRoom('{{ $room['room'] }}')"
                                    >
                                        <span class="admin-live-room__names" dir="auto">{{ $room['names'] }}</span>
                                        <span class="admin-live-room__set" dir="auto">{{ $room['math'] ? __('admin.live_broadcast.match.math') : $room['subject'] }}</span>
                                        @if ($room['room'] === $chosenRoom)
                                            <span><span class="admin-live-tag admin-live-tag--good">{{ __('admin.live_broadcast.match.chosen') }}</span></span>
                                        @endif
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                <form
                    class="admin-live-key"
                    x-data
                    x-on:submit.prevent="
                        const code = $refs.pin.value
                        $refs.pin.value = ''
                        $wire.findMatch(code).catch(() => {})
                    "
                >
                    <label class="admin-live-key__label" for="live-room-pin">{{ __('admin.live_broadcast.match.pin') }}</label>
                    <div class="admin-live-pin">
                        <div wire:ignore>
                            <x-filament::input.wrapper prefix-icon="heroicon-o-hashtag">
                                <x-filament::input
                                    type="text"
                                    id="live-room-pin"
                                    x-ref="pin"
                                    inputmode="numeric"
                                    pattern="[0-9]*"
                                    maxlength="6"
                                    autocomplete="off"
                                    aria-describedby="live-room-pin-help live-search-notice"
                                />
                            </x-filament::input.wrapper>
                        </div>
                        <x-filament::button type="submit" color="gray" icon="heroicon-o-magnifying-glass" wire:target="findMatch">
                            {{ __('admin.live_broadcast.match.find') }}
                        </x-filament::button>
                    </div>
                    <p id="live-room-pin-help" class="admin-live-key__status">{{ __('admin.live_broadcast.match.pin_help') }}</p>
                    <p id="live-search-notice" class="admin-live-key__error" role="alert">{{ $isSearchNotice ? __('admin.live_broadcast.match.notices.'.$notice) : '' }}</p>
                </form>
            </div>
        </div>

        @if (! $isMatchFirst && $match !== null)
            @include('filament.pages.live-broadcast.notice')
        @endif

        @unless ($isMatchFirst)
            @include('filament.pages.live-broadcast.found')
        @endunless

        <form wire:key="live-caption-form" class="admin-live-key admin-live-caption" wire:submit="saveCaption">
            <label class="admin-live-key__label" for="live-caption">{{ __('admin.live_broadcast.match.caption') }}</label>
            <div class="admin-live-pin">
                <x-filament::input.wrapper :valid="$captionError === null">
                    <x-filament::input
                        type="text"
                        id="live-caption"
                        wire:model="caption"
                        maxlength="{{ $captionLength }}"
                        autocomplete="off"
                        aria-describedby="live-caption-help live-caption-error"
                    />
                </x-filament::input.wrapper>
                <x-filament::button type="submit" color="gray" icon="heroicon-o-check" wire:target="saveCaption">
                    {{ __('admin.live_broadcast.actions.save_caption') }}
                </x-filament::button>
            </div>
            <p id="live-caption-help" class="admin-live-key__status">{{ __('admin.live_broadcast.match.caption_help', ['count' => $captionLength]) }}</p>
            <p id="live-caption-error" class="admin-live-key__error" role="alert">{{ $captionError === null ? '' : __('admin.live_broadcast.match.'.$captionError, ['count' => $captionLength]) }}</p>
        </form>
    </div>
</x-filament::section>
