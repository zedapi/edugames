@props(['title', 'steps', 'subtitle' => null, 'alert' => null, 'note' => null, 'finish' => null])

<div {{ $attributes->class(['setup-steps']) }} data-setup-pending>
    <div class="setup-steps__scroll" data-setup-scroll>
        <div class="setup-steps__head">
            <h2 class="setup-steps__title">{{ $title }}</h2>
            @if ($subtitle)
                <p class="setup-steps__subtitle">{{ $subtitle }}</p>
            @endif
        </div>

        @if (count($steps) > 1)
            <ol class="setup-steps__path" aria-label="{{ __('game_shell.steps') }}">
                @foreach ($steps as $step)
                    <li class="setup-steps__item" data-setup-item="{{ $step['name'] }}" hidden>
                        <button type="button" class="setup-steps__press">
                            <span class="setup-steps__mark" aria-hidden="true">
                                <x-menu.icon :name="$step['icon']" class="setup-steps__icon" />
                                <x-menu.icon name="check" class="setup-steps__check" />
                            </span>
                            <span class="setup-steps__label">{{ $step['label'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ol>
        @endif

        {{ $slot }}
    </div>

    <div class="setup-steps__foot">
        <div class="setup-steps__alert">
            <x-menu.icon name="warning" aria-hidden="true" />
            <p {{ ($alert?->attributes ?? $attributes->only([]))->merge(['role' => 'alert', 'hidden' => true]) }}></p>
        </div>
        <p {{ ($note?->attributes ?? $attributes->only([]))->class(['setup-steps__note']) }} data-setup-note hidden></p>
        <div class="setup-steps__actions">
            <button type="button" class="setup-steps__back" data-setup-back hidden>
                <x-menu.icon name="chevron-left" aria-hidden="true" />
                <span>{{ __('game_shell.step_back') }}</span>
            </button>
            <button type="button" class="setup-steps__main" data-setup-next hidden>
                {{ __('game_shell.step_next') }}
            </button>
            <div class="setup-steps__finish" data-setup-finish hidden>{{ $finish }}</div>
        </div>
    </div>
</div>
