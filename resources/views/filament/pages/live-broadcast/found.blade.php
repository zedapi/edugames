@if ($match !== null)
    <div class="admin-live-found" wire:key="live-found-{{ $match['room'] }}">
        <h3 id="live-found-heading" class="admin-live-subheading admin-live-heading" tabindex="-1" aria-describedby="live-found-people">{{ __('admin.live_broadcast.match.viewed') }}</h3>
        <p class="admin-live-found__state">
            @if ($isElsewhere)
                <span class="admin-live-tag admin-live-tag--warning">{{ __('admin.live_broadcast.match.not_on_air') }}</span>
            @endif
            @if ($isChosen)
                <span class="admin-live-tag admin-live-tag--good">{{ __('admin.live_broadcast.match.chosen') }}</span>
            @endif
            @if (Lang::has('admin.live_broadcast.match.statuses.'.$match['status']))
                <span class="admin-live-tag">{{ __('admin.live_broadcast.match.statuses.'.$match['status']) }}</span>
            @endif
        </p>

        <div id="live-found-people" class="admin-live-found__people">
            @include('filament.pages.live-broadcast.people', ['match' => $match, 'isShort' => ! $isOffered])
        </div>

        @if ($match['private'])
            <p class="admin-live-note">{{ __('admin.live_broadcast.match.private_help') }}</p>
        @endif

        @if ($match['math'])
            <p class="admin-live-key__status">{{ __('admin.live_broadcast.match.math_help') }}</p>
        @elseif ($questionsVersion !== null)
            <div wire:key="live-questions-{{ $questionsVersion }}" wire:ignore>
                @if ($questions !== null)
                    <details class="admin-live-details">
                        <summary>
                            <span>{{ __('admin.live_broadcast.match.open_questions') }}</span>
                            <span class="admin-live-key__status">{{ __('admin.live_broadcast.match.questions', ['count' => $match['count']]) }}</span>
                        </summary>
                        @include('filament.pages.live-broadcast.questions')
                    </details>
                @endif
            </div>
        @endif

        @if ($isOffered)
            @if ($obstacle !== null)
                <p class="admin-live-note admin-live-note--warning">{{ trans_choice('admin.live_broadcast.match.obstacles.'.$obstacle, max(1, count($match['too_long'])), ['numbers' => implode(', ', $match['too_long'])]) }}</p>
            @endif

            <div class="admin-live-found__action">{{ $putOnAir }}</div>
        @endif
    </div>
@endif
