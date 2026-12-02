@php
    $locale = $locale ?? ($user->locale ?? app()->getLocale());
    $userName = $user->name ?? __('notifications.senders.user', [], $locale);
    $appName = $appName ?? config('app.name', 'EduGames.uz');
    $subject = $subject ?? __('billing.failure.email_subject', [], $locale);
    $preheader = $preheader ?? __('billing.failure.email_intro', ['name' => $userName], $locale);
    $headerCaption = $headerCaption ?? __('billing.receipt.brand_tagline', [], $locale);
    $supportUrl = $supportUrl ?? \App\Support\Localization::appAbsoluteUrl(\App\Support\Localization::path('/support', $locale));
    $retryUrl = $retryUrl ?? \App\Support\Localization::appAbsoluteUrl(\App\Support\Localization::path('/pricing', $locale));
    $footerText = $footerText ?? __('auth.mail.footer', [], $locale);
@endphp

@extends('emails.layouts.transactional')

@section('email-content')
    <div style="margin:0 0 16px;">
        <span style="display:inline-block; padding:8px 14px; border-radius:999px; background:#fff7ed; color:#c2410c; font-size:12px; line-height:1.2; font-weight:800; letter-spacing:0.05em; text-transform:uppercase;">
            {{ __('billing.failure.retry_cta', [], $locale) }}
        </span>
    </div>

    <h1 style="margin:0 0 14px; font-size:30px; line-height:1.2; color:#111827; font-weight:800;">
        {{ __('billing.failure.email_subject', [], $locale) }}
    </h1>

    <p style="margin:0 0 20px; color:#374151; font-size:16px; line-height:1.75;">
        {{ __('billing.failure.email_intro', ['name' => $userName], $locale) }}
    </p>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 18px; border:1px solid #e5e7eb; border-radius:20px; overflow:hidden; background:#ffffff;">
        <tr>
            <td style="padding:15px 18px; border-bottom:1px solid #eef2f7; color:#64748b; font-size:13px; line-height:1.5; font-weight:600;">
                {{ __('billing.failure.payment_id', [], $locale) }}
            </td>
            <td align="right" style="padding:15px 18px; border-bottom:1px solid #eef2f7;">
                <code style="display:inline-block; margin:0; padding:6px 10px; border-radius:10px; background:#f8fafc; color:#0f172a; font-family:Consolas, Menlo, monospace; font-size:13px; font-weight:700; letter-spacing:0.08em;">
                    {{ $payment?->displayReference() ?? '-' }}
                </code>
            </td>
        </tr>
        <tr>
            <td style="padding:15px 18px; color:#64748b; font-size:13px; line-height:1.5; font-weight:600;">
                {{ __('billing.failure.payment_method', [], $locale) }}
            </td>
            <td align="right" style="padding:15px 18px; color:#0f172a; font-size:14px; line-height:1.5; font-weight:700;">
                {{ $payment->provider?->displayName($locale) ?? __('billing.unknown_provider', [], $locale) }}
            </td>
        </tr>
    </table>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 18px; background:#fff7ed; border:1px solid #fed7aa; border-radius:16px;">
        <tr>
            <td style="padding:14px 16px; color:#9a3412; font-size:14px; line-height:1.7;">
                {{ __('billing.failure.retry_note', [], $locale) }}
            </td>
        </tr>
    </table>

    <p style="margin:0 0 18px; text-align:center;">
        <a href="{{ $retryUrl }}" style="display:inline-block; min-width:240px; padding:15px 24px; border-radius:999px; background:#2563eb; color:#ffffff; text-decoration:none; text-align:center; font-size:15px; line-height:1.2; font-weight:700;">
            {{ __('billing.failure.retry_cta', [], $locale) }}
        </a>
    </p>

    <p style="margin:0; color:#475569; font-size:14px; line-height:1.7;">
        {{ __('billing.receipt.support', [], $locale) }}:
        <a href="{{ $supportUrl }}" style="color:#2563eb; text-decoration:underline;">{{ $supportUrl }}</a>
    </p>
@endsection
