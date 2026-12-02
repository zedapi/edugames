{!! $headline !!}
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

{!! strip_tags($greeting) !!}

✓ {!! $accountReady !!}

{!! $intro !!}

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
{!! $featuresIntro !!}
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
@foreach ((array) $features as $index => $feature)
  {!! $index + 1 !!}. {!! $feature !!}
@endforeach

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

{!! $ctaText !!}: {!! $ctaUrl !!}

{!! $supportText !!}: {!! $supportUrl !!}

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

{!! $securityText !!}

{!! $thanksText !!}
{!! $signature !!}
