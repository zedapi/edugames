@extends('emails.layouts.transactional')

{{-- ── PURPLE HEADER: ENVELOPE + LOCK ICON ─────────────── --}}
@section('email-header-extra')
<div style="margin-top:22px;text-align:center;">
    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto;">
        <tr>
            <td style="width:80px;height:80px;border-radius:50%;background:rgba(255,255,255,0.15);text-align:center;vertical-align:middle;">
                <svg width="44" height="44" viewBox="0 0 44 44" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                    {{-- envelope body --}}
                    <rect x="4" y="10" width="36" height="24" rx="4" fill="rgba(255,255,255,0.2)" stroke="rgba(255,255,255,0.9)" stroke-width="1.8"/>
                    {{-- envelope flap --}}
                    <path d="M4 14l18 12 18-12" stroke="rgba(255,255,255,0.9)" stroke-width="1.8" stroke-linecap="round"/>
                    {{-- lock badge circle --}}
                    <circle cx="33" cy="33" r="10" fill="#5b21b6" stroke="rgba(255,255,255,0.6)" stroke-width="2"/>
                    {{-- lock body --}}
                    <rect x="29" y="33.5" width="8" height="6.5" rx="1.5" fill="white"/>
                    {{-- lock shackle --}}
                    <path d="M31 33.5v-2a2 2 0 0 1 4 0v2" stroke="white" stroke-width="1.8" stroke-linecap="round"/>
                    {{-- keyhole dot --}}
                    <circle cx="33" cy="36.5" r="1" fill="#5b21b6"/>
                </svg>
            </td>
        </tr>
    </table>
</div>
@endsection

@section('email-content')
@php $locale = $locale ?? app()->getLocale(); @endphp

{{-- ── PURPOSE BADGE ───────────────────────────────────── --}}
@if (!empty($purposeBadge))
    <div style="margin:0 0 18px;text-align:center;">
        <span style="display:inline-block;padding:7px 18px;border-radius:999px;background:#ede9fe;color:#5b21b6;font-size:12px;font-weight:800;letter-spacing:0.07em;text-transform:uppercase;">
            {{ $purposeBadge }}
        </span>
    </div>
@endif

{{-- ── HEADLINE ─────────────────────────────────────────── --}}
<h1 style="margin:0 0 14px;font-size:26px;line-height:1.2;color:#0f172a;font-weight:800;text-align:center;letter-spacing:-0.01em;">
    {{ $headline }}
</h1>

{{-- ── GREETING ─────────────────────────────────────────── --}}
<p style="margin:0 0 8px;font-size:16px;line-height:1.75;color:#374151;text-align:center;">
    {{ $greeting }}
</p>

<p style="margin:0 0 24px;font-size:15px;line-height:1.75;color:#374151;text-align:center;">
    {{ $intro }}
</p>

{{-- ── CODE BOX ─────────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px;background:#f5f3ff;border:2px solid #c4b5fd;border-radius:22px;">
    <tr>
        <td style="padding:28px 24px;text-align:center;">
            <div style="margin:0 0 12px;font-size:11px;line-height:1.4;text-transform:uppercase;letter-spacing:2px;color:#7c3aed;font-weight:800;">
                {{ $codeLabel }}
            </div>
            <div style="font-size:42px;line-height:1;letter-spacing:12px;color:#0f172a;font-weight:800;font-family:Consolas,Menlo,monospace;padding-left:12px;">
                {{ $code }}
            </div>
        </td>
    </tr>
</table>

{{-- ── EXPIRES STRIP ────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 22px;border-radius:14px;background:#f8fafc;border:1px solid #e2e8f0;">
    <tr>
        <td style="padding:12px 16px;color:#475569;font-size:14px;line-height:1.7;text-align:center;font-weight:600;">
            &#x23F0; &nbsp;{{ $expiresText }}
        </td>
    </tr>
</table>

{{-- ── SECURITY HIGHLIGHTS ──────────────────────────────── --}}
@if (!empty($highlights))
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 22px;">
        <tr>
            @php
                $hlIcons = [
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto 8px;"><path d="M12 3l7 3v5c0 4.5-3 8-7 9C5 19 2 15.5 2 11V6l10-3Z" stroke="#7c3aed" stroke-width="1.8" stroke-linejoin="round"/><path d="M8.5 12l2.5 2.5 4-4" stroke="#7c3aed" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto 8px;"><path d="M12 3l7 3v5c0 4.5-3 8-7 9C5 19 2 15.5 2 11V6l10-3Z" stroke="#7c3aed" stroke-width="1.8" stroke-linejoin="round"/><rect x="9.5" y="11.5" width="5" height="4" rx="1" stroke="#7c3aed" stroke-width="1.6"/><path d="M11 11.5V10a1 1 0 0 1 2 0v1.5" stroke="#7c3aed" stroke-width="1.6" stroke-linecap="round"/></svg>',
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto 8px;"><rect x="3" y="6" width="18" height="14" rx="2" stroke="#7c3aed" stroke-width="1.8"/><path d="M3 10l9 6 9-6" stroke="#7c3aed" stroke-width="1.8" stroke-linecap="round"/></svg>',
                ];
            @endphp
            @foreach ((array) $highlights as $hi => $highlight)
                <td style="width:33.33%;padding:0 4px 0;vertical-align:top;">
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#faf5ff;border:1px solid #e9d5ff;border-radius:16px;">
                        <tr>
                            <td style="padding:14px 8px;text-align:center;color:#5b21b6;font-size:12px;line-height:1.55;font-weight:700;">
                                {!! $hlIcons[$hi] ?? $hlIcons[0] !!}
                                {{ $highlight }}
                            </td>
                        </tr>
                    </table>
                </td>
            @endforeach
        </tr>
    </table>
@endif

{{-- ── IGNORE NOTICE ────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px;border-radius:14px;background:#f8fafc;border:1px solid #e2e8f0;">
    <tr>
        <td style="padding:14px 16px;color:#64748b;font-size:13px;line-height:1.75;text-align:center;">
            {{ $ignoreText }}
        </td>
    </tr>
</table>

{{-- ── SUPPORT LINK ─────────────────────────────────────── --}}
@if (!empty($supportUrl))
    <p style="margin:0;font-size:14px;line-height:1.75;color:#4b5563;text-align:center;">
        {{ $supportLabel ?? __('auth.support', [], $locale) }}:
        <a href="{{ $supportUrl }}" style="color:#7c3aed;text-decoration:underline;font-weight:600;">{{ $supportUrl }}</a>
    </p>
@endif

@endsection
