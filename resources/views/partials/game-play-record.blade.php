@if (! empty($playRecord))
    <script type="application/json" data-game-play-record>@json($playRecord, \App\Support\Json::SCRIPT)</script>
@endif
