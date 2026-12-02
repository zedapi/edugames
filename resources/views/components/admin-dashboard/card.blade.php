@props([
    'id',
    'title',
    'description' => null,
    'icon' => null,
    'accent' => 'blue',
    'controls' => null,
])

<section
    {{ $attributes->class(['admin-dash-card']) }}
    aria-labelledby="{{ $id }}-title"
>
    <div class="admin-dash-card__head">
        <div class="admin-dash-card__title-group">
            @if (filled($icon))
                <span class="admin-dash-card__icon admin-dash-card__icon--{{ $accent }}" aria-hidden="true">
                    <x-filament::icon :icon="$icon" class="admin-dash-card__icon-glyph" />
                </span>
            @endif

            <div class="admin-dash-card__headings">
                <h2 id="{{ $id }}-title" class="admin-dash-card__title">{{ $title }}</h2>

                @if (filled($description))
                    <p class="admin-dash-card__description">{{ $description }}</p>
                @endif
            </div>
        </div>

        @if (filled($controls))
            <div class="admin-dash-card__controls">{{ $controls }}</div>
        @endif
    </div>

    {{ $slot }}
</section>
