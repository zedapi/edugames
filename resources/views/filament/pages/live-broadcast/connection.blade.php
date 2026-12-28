@php
    $texts = [
        'actions' => [
            'start' => __('admin.live_broadcast.actions.start'),
            'hide' => __('admin.live_broadcast.actions.hide'),
            'resume' => __('admin.live_broadcast.actions.resume'),
            'stop' => __('admin.live_broadcast.actions.stop'),
            'save_channel' => __('admin.live_broadcast.actions.save_channel'),
            'put_on_air' => __('admin.live_broadcast.actions.put_on_air'),
            'take_off_air' => __('admin.live_broadcast.actions.take_off_air'),
            'save_caption' => __('admin.live_broadcast.actions.save_caption'),
            'set_sound' => __('admin.live_broadcast.sound.title'),
        ],
        'about_match' => ['put_on_air', 'take_off_air'],
        'outdated' => __('admin.live_broadcast.connection.outdated'),
        'unsent' => __('admin.live_broadcast.connection.unsent'),
        'undone' => __('admin.live_broadcast.connection.undone'),
        'back' => __('admin.live_broadcast.connection.back_title'),
        'back_channel' => __('admin.live_broadcast.connection.back_channel_title'),
    ];
@endphp

<div
    wire:ignore
    class="admin-live-alert"
    role="alert"
    x-data="{
        texts: @js($texts),
        names(commands) { return commands.map((command) => this.texts.actions[command]).join(', ') },
        get missed() { return this.link.undone.filter((command) => command !== 'save_channel') },
        get link() { return $store.liveConnection ?? { problem: null, unsent: [], undone: [] } },
    }"
>
    <template x-if="link.problem !== null">
        <div class="admin-live-alert__box admin-live-alert__box--danger">
            <x-filament::icon icon="heroicon-o-signal-slash" class="admin-live-alert__icon" />
            <div>
                <p class="admin-live-alert__title" x-show="link.problem === 'lost'">{{ __('admin.live_broadcast.connection.lost_title') }}</p>
                <p class="admin-live-alert__title" x-show="link.problem === 'expired'">{{ __('admin.live_broadcast.connection.expired_title') }}</p>
                <p class="admin-live-alert__title" x-show="link.problem === 'error'">{{ __('admin.live_broadcast.connection.error_title') }}</p>
                <p x-text="link.unsent.length > 0 ? texts.unsent.replace(':action', names(link.unsent)) : texts.outdated"></p>
                <p x-show="link.unsent.some((command) => texts.about_match.includes(command))">{{ __('admin.live_broadcast.connection.match_unknown') }}</p>
                <p class="admin-live-alert__links">
                    <a class="admin-live-link" href="{{ \App\Filament\Pages\LiveBroadcast::STUDIO_URL }}" target="_blank" rel="noopener noreferrer">{{ __('admin.live_broadcast.studio.check') }}</a>
                    <button type="button" class="admin-live-link" x-show="link.problem !== 'lost'" x-on:click="link.reload()">{{ __('admin.live_broadcast.connection.reload') }}</button>
                </p>
            </div>
        </div>
    </template>
    <template x-if="link.problem === null && link.undone.length > 0">
        <div class="admin-live-alert__box admin-live-alert__box--warning">
            <x-filament::icon icon="heroicon-o-exclamation-triangle" class="admin-live-alert__icon" />
            <div>
                <p class="admin-live-alert__title" x-text="missed.length > 0 ? texts.back : texts.back_channel"></p>
                <p x-show="missed.length > 0" x-text="texts.undone.replace(':action', names(missed))"></p>
                <p x-show="link.undone.includes('save_channel')">{{ __('admin.live_broadcast.connection.channel_unknown') }}</p>
                <p class="admin-live-alert__links">
                    <button type="button" class="admin-live-link" x-show="link.undone.includes('save_channel')" x-on:click="link.reload()">{{ __('admin.live_broadcast.connection.reload') }}</button>
                    <button type="button" class="admin-live-link" x-on:click="link.dismiss()">{{ __('admin.live_broadcast.connection.dismiss') }}</button>
                </p>
            </div>
        </div>
    </template>
</div>
