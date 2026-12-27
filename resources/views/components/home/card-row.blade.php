@props(['name', 'title', 'cards', 'pausable' => false])

<div class="home-hero__row home-hero__row--{{ $name }}" role="group" aria-labelledby="home-hero-{{ $name }}" data-turn-row="{{ $name }}">
    <div class="home-hero__bar">
        <h2 id="home-hero-{{ $name }}" class="home-hero__label">{{ $title }}</h2>
        <div class="home-hero__controls" data-turn-controls hidden>
            @if ($pausable)
                <button type="button" class="home-hero__control home-hero__control--pause" data-turn-pause data-hero-item="pause" data-label-pause="{{ __('home.hero.pause') }}" data-label-resume="{{ __('home.hero.resume') }}" aria-label="{{ __('home.hero.pause') }}">
                    <span><x-menu.icon name="pause" aria-hidden="true" /><x-menu.icon name="play" aria-hidden="true" /></span>
                </button>
            @endif
            <button type="button" class="home-hero__control" data-turn-arrow="-1" data-hero-item="arrow" aria-label="{{ __("home.hero.{$name}_previous") }}">
                <span><x-menu.icon name="chevron-left" aria-hidden="true" /></span>
            </button>
            <span class="home-hero__time" aria-hidden="true"><span data-turn-bar></span></span>
            <button type="button" class="home-hero__control" data-turn-arrow="1" data-hero-item="arrow" aria-label="{{ __("home.hero.{$name}_next") }}">
                <span><x-menu.icon name="chevron-right" aria-hidden="true" /></span>
            </button>
        </div>
    </div>
    <ul class="home-hero__cards" data-turn-cards>
        @foreach (array_slice($cards, 0, 3) as $card)
            <li class="home-hero__place" data-turn-place><x-home.hero-card :card="$card" :lazy="$loop->index === 2" /></li>
        @endforeach
    </ul>
    <template>@foreach (array_slice($cards, 3) as $card)<x-home.hero-card :card="$card" queued />@endforeach</template>
</div>
