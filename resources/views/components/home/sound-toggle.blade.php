<div class="home-sound" data-home-sound data-src="{{ \App\Support\MediaAsset::url('home/home-theme.mp3') }}" hidden>
    <p class="home-sound__status" role="status" data-home-sound-status></p>
    <button type="button" class="home-sound__button" data-state="off" aria-pressed="false" aria-label="{{ __('home.sound.label') }}" title="{{ __('home.sound.play') }}" data-title-play="{{ __('home.sound.play') }}" data-title-stop="{{ __('home.sound.stop') }}" data-failed="{{ __('home.sound.failed') }}">
        <x-menu.icon name="volume-off" class="home-sound__icon home-sound__icon--off" aria-hidden="true" />
        <x-menu.icon name="volume-high" class="home-sound__icon home-sound__icon--on" aria-hidden="true" />
    </button>
</div>
