@if (app(\App\Services\Home\HomeCardExperiment::class)->enabled() && ! \App\Http\Middleware\RecordVisitorAnalytics::isBotAgent(request()->userAgent()))
    @php
        $homeCardsPlay = [
            'url' => route('api.home-cards.events.store'),
            'game' => $game,
            'counted' => in_array($game, \App\Services\Home\HomeCardEvents::COUNTED_GAMES, true),
        ];
    @endphp
    <script type="application/json" data-home-cards-play>@json($homeCardsPlay, \App\Support\Json::SCRIPT)</script>
    @vite('resources/js/home-cards-play.js')
@endif
