<div wire:key="live-preview-{{ $shows }}" class="admin-live-preview" x-data="{ loaded: false }">
    @if ($url !== null)
        <img
            src="{{ $url }}"
            alt="{{ __('admin.live_broadcast.preview.'.($shows === 'card' ? 'alt_card' : 'alt')) }}"
            width="1920"
            height="1080"
            x-init="loaded = $el.complete && $el.naturalWidth > 0"
            x-show="loaded"
            x-on:load="loaded = true"
            x-on:error="loaded = false"
        />
    @endif

    <div class="admin-live-preview__empty" x-show="! loaded">
        <x-filament::icon icon="heroicon-o-video-camera-slash" />
        <span>{{ __('admin.live_broadcast.preview.empty') }}</span>
    </div>
</div>
