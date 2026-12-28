<ol class="admin-live-questions">
    @foreach ($questions as $question)
        <li class="admin-live-question" value="{{ $question['number'] }}">
            <p class="admin-live-question__text" dir="auto">{{ $question['text'] }}</p>

            @if ($question['too_long'])
                <span class="admin-live-tag admin-live-tag--warning">{{ __('admin.live_broadcast.match.question_long') }}</span>
            @endif

            @if ($question['image'] !== null)
                <div x-data="{ failed: false }" class="admin-live-question__picture">
                    <img
                        src="{{ $question['image'] }}"
                        alt="{{ __('admin.live_broadcast.match.image') }}"
                        loading="lazy"
                        referrerpolicy="no-referrer"
                        x-show="! failed"
                        x-on:error="failed = true"
                    />
                    <p x-show="failed" x-cloak>{{ __('admin.live_broadcast.match.image_broken') }}</p>
                </div>
                @unless ($question['on_air'])
                    <span class="admin-live-tag admin-live-tag--warning">{{ __('admin.live_broadcast.match.not_visible') }}</span>
                @endunless
            @elseif ($question['broken'])
                <span class="admin-live-tag admin-live-tag--warning">{{ __('admin.live_broadcast.match.image_broken') }}</span>
            @endif

            <ul class="admin-live-options">
                @foreach ($question['options'] as $option)
                    <li @class(['admin-live-option', 'admin-live-option--correct' => $option['correct']])>
                        <span dir="auto">{{ $option['text'] }}</span>
                        @if ($option['correct'])
                            <x-filament::icon icon="heroicon-m-check-circle" />
                            <span class="admin-dash-sr-only">{{ __('admin.live_broadcast.match.correct') }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </li>
    @endforeach
</ol>
