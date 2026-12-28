@php
    $people = [$match['host'] ?? null, $match['guest'] ?? null];
@endphp

@if ($isShort ?? false)
    @foreach (array_filter($people) as $person)
        <p class="admin-live-person__facts">
            <strong dir="auto">{{ $person['name'] }}</strong>
            @if ($person['bot'])
                <span>{{ __('admin.live_broadcast.match.bot') }}</span>
            @else
                @include('filament.pages.live-broadcast.link')
            @endif
        </p>
    @endforeach
@else
    <div class="admin-live-people">
        @foreach ($people as $person)
            @if ($loop->index === 1)
                <span class="admin-live-people__and">{{ __('admin.live_broadcast.match.versus') }}</span>
            @endif

            <div class="admin-live-person">
                @if ($person === null)
                    <p class="admin-live-person__missing">{{ __('admin.live_broadcast.match.waiting_guest') }}</p>
                @else
                    <p class="admin-live-person__name" dir="auto">{{ $person['name'] }}</p>
                    <p class="admin-live-person__facts">
                        <span>{{ __('admin.live_broadcast.match.'.($person['bot'] ? 'bot' : 'person')) }}</span>
                        @unless ($person['bot'])
                            @include('filament.pages.live-broadcast.link')
                        @endunless
                    </p>
                @endif
            </div>
        @endforeach
    </div>
@endif

@if ($match !== null)
    <p class="admin-live-set">
        @if ($match['math'])
            <strong>{{ __('admin.live_broadcast.match.math') }}</strong>
        @else
            <span>{{ __('admin.live_broadcast.match.subject') }}:</span>
            <strong dir="auto">{{ $match['subject'] }}</strong>
            <span @class(['admin-live-tag', 'admin-live-tag--warning' => $match['private']])>{{ __('admin.live_broadcast.match.'.($match['private'] ? 'private' : 'public')) }}</span>
        @endif
    </p>
@endif

@if ($isAsked ?? false)
    <div class="admin-live-note">
        @if ($replaces !== null)
            <p dir="auto">{{ $replaces }}</p>
        @endif
        @if (filled($storedCaption))
            <p dir="auto">{{ __('admin.live_broadcast.confirm.put_on_air_caption', ['caption' => $storedCaption]) }}</p>
        @endif
        @if ($isCaptionUnsaved)
            <p>{{ __('admin.live_broadcast.confirm.put_on_air_caption_unsaved') }}</p>
        @endif
        <p>{{ __('admin.live_broadcast.confirm.put_on_air_children') }}</p>
        @if ($isHidden)
            <p>{{ __('admin.live_broadcast.confirm.put_on_air_hidden') }}</p>
        @endif
    </div>
@endif
