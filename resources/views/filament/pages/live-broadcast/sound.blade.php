<div class="admin-live-sound" role="group" aria-labelledby="live-sound-title" wire:key="live-sound">
    <p id="live-sound-title" class="admin-live-key__label">{{ __('admin.live_broadcast.sound.title') }}</p>

    @foreach ($switches as $part => $isOn)
        <button
            type="button"
            role="switch"
            id="live-sound-{{ $part }}"
            class="admin-live-switch"
            wire:key="live-sound-{{ $part }}"
            wire:click="setSound('{{ $part }}', {{ $isOn ? 'false' : 'true' }})"
            wire:loading.attr="aria-busy"
            wire:target="setSound"
            aria-checked="{{ $isOn ? 'true' : 'false' }}"
            aria-describedby="live-sound-help live-sound-status"
            @disabled($refusal !== null)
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
        {{ __('admin.live_broadcast.'.($refusal === null ? 'sound.'.$status : 'refusals.'.$refusal)) }}
    </p>
    <p id="live-sound-help" class="admin-live-key__status">{{ __('admin.live_broadcast.sound.help') }}</p>
</div>
