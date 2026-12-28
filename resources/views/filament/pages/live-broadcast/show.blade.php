<x-filament::section
    icon="heroicon-o-trophy"
    class="admin-live-show admin-live-watch"
    x-bind:data-stale="$store.liveConnection?.problem ? 'yes' : null"
>
    <x-slot name="heading">{{ __('admin.live_broadcast.show.title') }}</x-slot>
    <x-slot name="afterHeader">
        @include('filament.pages.live-broadcast.stale')
    </x-slot>

    <div wire:key="live-show-situation" class="admin-live-situation admin-live-situation--{{ $tone }}">
        <div role="status">
            <p id="live-show-state" class="admin-live-situation__title admin-live-heading" tabindex="-1">{{ $title }}</p>
            @if ($names !== null)
                <p class="admin-live-situation__names">{{ $names }}</p>
            @endif
            <p>{{ $sees }} {{ $help }}</p>
            @if ($isCounted)
                <p>{{ __('admin.live_broadcast.show.counted') }}</p>
            @endif
        </div>

        @if ($left !== null)
            <p class="admin-live-clock">
                <span>{{ $leftLabel }}</span>
                <strong>{{ $left }}</strong>
            </p>
        @endif
    </div>
</x-filament::section>
