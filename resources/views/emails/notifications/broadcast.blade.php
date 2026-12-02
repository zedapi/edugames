@extends('emails.layouts.transactional')

@section('email-content')
    @if ($greeting !== '')
        <p style="margin:0 0 12px; font-size:16px; line-height:1.7; color:#111827; font-weight:700;">
            {{ $greeting }}
        </p>
    @endif

    <h1 style="margin:0 0 14px; font-size:26px; line-height:1.3; color:#111827; font-weight:800;">
        {{ $subject }}
    </h1>

    <div style="margin:0 0 20px; font-size:16px; line-height:1.75; color:#374151;">
        {!! $bodyHtml !!}
    </div>

    @if (filled($actionUrl) && filled($actionText))
        <p style="margin:0 0 22px; text-align:center;">
            <a href="{{ $actionUrl }}" style="display:inline-block; min-width:240px; padding:15px 24px; border-radius:999px; background:#2563eb; color:#ffffff; text-decoration:none; text-align:center; font-size:15px; line-height:1.2; font-weight:700;">
                {{ $actionText }}
            </a>
        </p>
    @endif

    <p style="margin:22px 0 0; padding-top:16px; border-top:1px solid #e2e8f0; color:#64748b; font-size:12px; line-height:1.7;">
        {{ $categoryNote }}<br>
        {{ __('notifications.email.sender_note', ['app' => $appName], $locale) }}<br>
        <a href="{{ $unsubscribeUrl }}" style="color:#2563eb; text-decoration:underline;">{{ __('notifications.email.unsubscribe', [], $locale) }}</a>
    </p>
@endsection
