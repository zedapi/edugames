@extends('emails.layouts.transactional')

@section('email-content')
@php
    $locale = $locale ?? app()->getLocale();

    $featureIconColors = [
        '#2563eb', // blue   – interactive games
        '#10b981', // green  – study materials
        '#7c3aed', // purple – tests
        '#f59e0b', // amber  – rating
        '#0ea5e9', // sky    – fun learning
    ];

    $featureIconSvgs = [
        // monitor / games
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"><rect x="3" y="4" width="18" height="13" rx="2" stroke="#fff" stroke-width="1.8"/><path d="M8 21h8M12 17v4" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/><path d="M9 9h2M13 9h2M12 8v2" stroke="#fff" stroke-width="1.6" stroke-linecap="round"/></svg>',
        // document / materials
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/><path d="M14 3v5h5M9 12h6M9 16h4" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/></svg>',
        // checkbox / tests
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"><rect x="3" y="3" width="18" height="18" rx="4" stroke="#fff" stroke-width="1.8"/><path d="M8 12l3 3 5-5" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        // bar chart / rating
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"><path d="M4 20h16" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/><rect x="5" y="13" width="3" height="7" rx="1" fill="#fff"/><rect x="10.5" y="8" width="3" height="12" rx="1" fill="#fff"/><rect x="16" y="4" width="3" height="16" rx="1" fill="#fff"/></svg>',
        // star / shield / fun learning
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"><path d="M12 3l2.5 5.5H20l-4.5 4 1.5 6L12 15.5 7 18.5l1.5-6L4 8.5h5.5L12 3Z" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/></svg>',
    ];
@endphp

{{-- ── WAVING HAND HERO ─────────────────────────────────── --}}
<div style="text-align:center;padding:4px 0 18px;">
    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto;">
        <tr>
            <td style="width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,#dbeafe 0%,#bfdbfe 100%);text-align:center;vertical-align:middle;font-size:38px;line-height:80px;">
                &#x1F44B;
            </td>
        </tr>
    </table>
</div>

{{-- ── HEADLINE ─────────────────────────────────────────── --}}
<h1 style="margin:0 0 14px;font-size:26px;line-height:1.2;color:#0f172a;font-weight:800;text-align:center;letter-spacing:-0.01em;">
    {{ $headline }}
</h1>

{{-- ── GREETING ─────────────────────────────────────────── --}}
<p style="margin:0 0 18px;font-size:16px;line-height:1.75;color:#374151;text-align:center;">
        {{ $greeting }}
</p>

{{-- ── ACCOUNT READY STRIP ──────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 20px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:18px;">
    <tr>
        <td style="padding:14px 18px;">
            <table role="presentation" cellspacing="0" cellpadding="0">
                <tr>
                    <td style="width:36px;height:36px;border-radius:50%;background:#22c55e;text-align:center;vertical-align:middle;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                            <path d="M5.75 12.35L10.1 16.75L18.25 7.75" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </td>
                    <td style="padding-left:12px;color:#15803d;font-size:15px;font-weight:700;">
                        {{ $accountReady }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

{{-- ── INTRO ────────────────────────────────────────────── --}}
<p style="margin:0 0 16px;font-size:15px;line-height:1.75;color:#374151;">
    {{ $intro }}
</p>

{{-- ── FEATURES HEADING ─────────────────────────────────── --}}
<p style="margin:0 0 14px;font-size:15px;font-weight:700;color:#0f172a;">
    {{ $featuresIntro }}
</p>

{{-- ── FEATURES LIST ────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 28px;">
    @foreach ((array) $features as $i => $feature)
        @php $color = $featureIconColors[$i] ?? '#2563eb'; $svg = $featureIconSvgs[$i] ?? ''; @endphp
        <tr>
            <td style="width:36px;padding:5px 0;vertical-align:middle;">
                <table role="presentation" cellspacing="0" cellpadding="0">
                    <tr>
                        <td style="width:32px;height:32px;border-radius:10px;background:{{ $color }};text-align:center;vertical-align:middle;">
                            {!! $svg !!}
                        </td>
                    </tr>
                </table>
            </td>
            <td style="padding:5px 0 5px 12px;vertical-align:middle;color:#374151;font-size:15px;line-height:1.55;font-weight:500;">
                {{ $feature }}
            </td>
        </tr>
    @endforeach
</table>

{{-- ── CTA BUTTON ──────────────────────────────────────── --}}
<p style="margin:0 0 24px;text-align:center;">
    <a href="{{ $ctaUrl }}"
       style="display:inline-block;min-width:250px;padding:15px 28px;border-radius:999px;background:#2563eb;color:#ffffff;text-decoration:none;text-align:center;font-size:15px;font-weight:700;letter-spacing:0.01em;">
        {{ $ctaText }} &nbsp;&#x2192;
    </a>
</p>

{{-- ── SUPPORT CARD ─────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 18px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:18px;">
    <tr>
        <td style="padding:14px 18px;">
            <table role="presentation" cellspacing="0" cellpadding="0">
                <tr>
                    <td style="width:32px;height:32px;border-radius:10px;background:#eff6ff;text-align:center;vertical-align:middle;">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                            <circle cx="12" cy="12" r="8.25" stroke="#2563eb" stroke-width="1.8"/>
                            <path d="M12 10.75v4.5M12 8.25h.01" stroke="#2563eb" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                    </td>
                    <td style="padding-left:12px;">
                        <div style="color:#64748b;font-size:13px;font-weight:600;margin-bottom:2px;">
                            {{ $supportText }}
                        </div>
                        <a href="{{ $supportUrl }}" style="color:#2563eb;text-decoration:underline;font-size:13px;">
                            {{ $supportUrl }}
                        </a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

{{-- ── SECURITY NOTICE ─────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 24px;background:#fffbeb;border:1px solid #fde68a;border-radius:14px;">
    <tr>
        <td style="padding:12px 16px;color:#92400e;font-size:13px;line-height:1.75;">
            {{ $securityText }}
        </td>
    </tr>
</table>

{{-- ── SIGNATURE ────────────────────────────────────────── --}}
<p style="margin:0 0 6px;color:#0f172a;font-size:15px;font-weight:800;">{{ $thanksText }}</p>
<p style="margin:0;color:#374151;font-size:14px;line-height:1.7;">{{ $signature }}</p>

@endsection
