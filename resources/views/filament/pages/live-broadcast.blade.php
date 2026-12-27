<x-filament-panels::page>
    <div wire:key="live-poll-{{ $this->pollInterval() }}" wire:poll.{{ $this->pollInterval() }}></div>

    {{ $this->content }}

    <x-filament::section icon="heroicon-o-video-camera">
        <x-slot name="heading">{{ __('admin.live_broadcast.sections.channel') }}</x-slot>
        <x-slot name="description">
            {{ $this->isChannelLocked() ? __('admin.live_broadcast.refusals.channel_in_use') : __('admin.live_broadcast.channel.description') }}
        </x-slot>

        <form
            class="admin-live-form"
            x-data
            x-on:submit.prevent="$wire.saveChannel($event.target.elements.stream_key.value).catch(() => {})"
        >
            {{ $this->form }}

            <div class="admin-live-key">
                <label class="admin-live-key__label" for="live-stream-key">
                    {{ __('admin.live_broadcast.channel.stream_key') }}
                </label>
                <x-filament::input.wrapper
                    prefix-icon="heroicon-o-key"
                    :valid="$this->streamKeyError === null"
                    :disabled="$this->isChannelLocked()"
                >
                    <div wire:ignore wire:key="live-key-{{ $this->isChannelLocked() ? 'locked' : 'open' }}">
                        <x-filament::input
                            type="password"
                            id="live-stream-key"
                            name="stream_key"
                            autocomplete="new-password"
                            spellcheck="false"
                            maxlength="128"
                            aria-describedby="live-stream-key-error live-stream-key-status"
                            :disabled="$this->isChannelLocked()"
                            x-bind:aria-invalid="$wire.streamKeyError === null ? null : 'true'"
                            x-on:live-channel-saved.window="$el.value = ''"
                        />
                    </div>
                </x-filament::input.wrapper>
                <p id="live-stream-key-error" class="admin-live-key__error" role="alert">{{ $this->streamKeyError === null ? '' : __('admin.live_broadcast.channel.'.$this->streamKeyError) }}</p>
                <p id="live-stream-key-status" class="admin-live-key__status">{{ $this->streamKeyStatus() }}</p>
            </div>

            <div>
                <x-filament::button type="submit" icon="heroicon-o-check" :disabled="$this->isChannelLocked()">
                    {{ __('admin.live_broadcast.actions.save_channel') }}
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>

    {{ $this->checklist }}
</x-filament-panels::page>
