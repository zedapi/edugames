<header class="fi-header fi-header-has-subheading admin-live-header">
    <div>
        <h1 class="fi-header-heading">{{ $heading }}</h1>
        <p class="fi-header-subheading">{{ $subheading }}</p>
    </div>

    <div class="admin-live-bar" data-live-facts="{{ json_encode($facts) }}">
        <div class="fi-header-actions-ctn">
            <x-filament::actions
                :actions="$actions"
                :wire:key="'live-header-actions-'.$actionsKey"
            />
        </div>

        @include('filament.pages.live-broadcast.connection')
    </div>

    <p class="admin-dash-sr-only" role="status">{{ $status }}</p>
</header>
