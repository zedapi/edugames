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
            x-on:submit.prevent="$wire.saveChannel($event.target.elements.stream_key.value)"
        >
            {{ $this->form }}

            <div class="admin-live-key">
                <label class="admin-live-key__label" for="live-stream-key">
                    {{ __('admin.live_broadcast.channel.stream_key') }}
                </label>
                <x-filament::input.wrapper prefix-icon="heroicon-o-key" :valid="! $errors->has('stream_key')">
                    <div wire:ignore>
                        <x-filament::input
                            type="password"
                            id="live-stream-key"
                            name="stream_key"
                            autocomplete="new-password"
                            spellcheck="false"
                            maxlength="128"
                            aria-describedby="live-stream-key-status"
                            x-on:live-channel-saved.window="$el.value = ''"
                        />
                    </div>
                </x-filament::input.wrapper>
                <p id="live-stream-key-status" class="admin-live-key__status">{{ $this->streamKeyStatus() }}</p>
                @error('stream_key')
                    <p class="fi-fo-field-wrp-error-message" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <x-filament::button type="submit" icon="heroicon-o-check" :disabled="$this->isChannelLocked()">
                    {{ __('admin.actions.save') }}
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>

    {{ $this->checklist }}
</x-filament-panels::page>
