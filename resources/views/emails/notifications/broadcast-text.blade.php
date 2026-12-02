@if (filled($greeting)){!! $greeting !!}

@endif{!! $subject !!}

{!! $bodyText !!}
@if (filled($actionUrl) && filled($actionText))

{!! $actionText !!}: {!! $actionUrl !!}
@endif

--
{!! $categoryNote !!}
{!! __('notifications.email.sender_note', ['app' => $appName], $locale) !!}
{!! __('notifications.email.unsubscribe', [], $locale) !!}: {!! $unsubscribeUrl !!}
{!! $footerText !!}
