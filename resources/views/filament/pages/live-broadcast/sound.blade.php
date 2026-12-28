@php
    $texts = [
        'outdated' => __('admin.live_broadcast.connection.outdated'),
        'unsent' => __('admin.live_broadcast.connection.unsent', ['action' => __('admin.live_broadcast.sound.title')]),
        'undone' => __('admin.live_broadcast.connection.undone', ['action' => __('admin.live_broadcast.sound.title')]),
    ];
@endphp

<div
    class="admin-live-sound"
    role="group"
    aria-labelledby="live-sound-title"
    wire:key="live-sound"
    x-data="{
        texts: @js($texts),
        changedAt: {},
        get missed() {
            const { problem, unsent, undone } = $store.liveConnection ?? { problem: null, unsent: [], undone: [] };

            if (problem !== null) return unsent.includes('set_sound') ? this.texts.unsent : this.texts.outdated;

            return undone.includes('set_sound') && $wire.soundReadyFor !== null ? this.texts.undone : null;
        },
        init() {
            new MutationObserver((changes) => changes.forEach(({ target }) => { this.changedAt[target.id] = Date.now() }))
                .observe(this.$el, { attributeFilter: ['aria-checked'], subtree: true });
        },
        isTooSoon(target) { return Date.now() - (this.changedAt[target.closest('[role=switch]')?.id] ?? 0) < {{ $pause }} },
    }"
    x-on:keydown.enter.capture="$event.repeat && $event.preventDefault()"
    x-on:click.capture="isTooSoon($event.target) && $event.stopPropagation()"
>
    <p id="live-sound-title" class="admin-live-key__label">{{ __('admin.live_broadcast.sound.title') }}</p>

    @foreach ($switches as $part => $isOn)
        <button
            type="button"
            role="switch"
            id="live-sound-{{ $part }}"
            class="admin-live-switch"
            wire:key="live-sound-{{ $part }}"
            @if ($refusal === null) wire:click="setSound('{{ $part }}', {{ $isOn ? 'false' : 'true' }})" @else aria-disabled="true" @endif
            wire:loading.attr="aria-busy"
            wire:target="setSound"
            aria-checked="{{ $isOn ? 'true' : 'false' }}"
            aria-describedby="{{ $help === null ? '' : 'live-sound-help ' }}live-sound-status"
        >
            <span>{{ __('admin.live_broadcast.sound.'.$part) }}</span>
            <span
                aria-hidden="true"
                @class([
                    'fi-toggle',
                    'fi-toggle-on' => $isOn,
                    'fi-toggle-off' => ! $isOn,
                    ...\Filament\Support\get_component_color_classes(\Filament\Support\View\Components\ToggleComponent::class, $isOn ? 'primary' : 'gray'),
                ])
            ><span></span></span>
        </button>
    @endforeach

    <p id="live-sound-status" class="admin-live-key__status" role="status">
        <span @class(['admin-live-sound__warning' => $status === 'late']) x-show="missed === null">{{ __('admin.live_broadcast.'.($refusal === null ? 'sound.'.$status : 'refusals.'.$refusal)) }}</span>
        <span class="admin-live-sound__warning" x-show="missed !== null" x-text="missed"></span>
    </p>
    @if ($help !== null)
        <p id="live-sound-help" class="admin-live-key__status">{{ __('admin.live_broadcast.sound.'.$help) }}</p>
    @endif
</div>
