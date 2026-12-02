{!! $headline !!}

{!! $greeting !!}

{!! $intro !!}

@if (! empty($steps) && is_array($steps))
{!! $stepsIntro !!}
@foreach ($steps as $i => $step)
{!! $i + 1 !!}. {!! $step !!}
@endforeach

@endif
{!! $ctaText !!}: {!! $ctaUrl !!}

{!! $addressNote !!}

@if (! empty($supportUrl))
{!! $supportLabel !!}: {!! $supportUrl !!}

@endif
{!! $ignoreText !!}

{!! $footerText !!}
