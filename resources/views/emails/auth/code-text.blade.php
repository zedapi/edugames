{!! $headline !!}

{!! $greeting !!}

{!! $intro !!}

{!! $codeLabel !!}: {!! $code !!}

{!! $expiresText !!}

@if (! empty($supportUrl))
{!! $supportLabel ?? __('auth.support', [], $locale ?? app()->getLocale()) !!}: {!! $supportUrl !!}

@endif
{!! $ignoreText !!}

{!! $footerText !!}
