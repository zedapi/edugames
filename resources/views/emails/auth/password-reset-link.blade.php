@extends('emails.layouts.transactional')

{{-- ── PURPLE HEADER: SHIELD + KEY ICON ─────────────────── --}}
@section('email-header-extra')
<div style="margin-top:22px;text-align:center;">
    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto;">
        <tr>
            <td style="width:80px;height:80px;border-radius:50%;background:rgba(255,255,255,0.15);text-align:center;vertical-align:middle;">
                <svg width="44" height="44" viewBox="0 0 44 44" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                    {{-- shield --}}
                    <path d="M22 5l13 5v9c0 8.5-5.6 14.8-13 17-7.4-2.2-13-8.5-13-17v-9l13-5Z" fill="rgba(255,255,255,0.18)" stroke="rgba(255,255,255,0.9)" stroke-width="1.8" stroke-linejoin="round"/>
                    {{-- key ring --}}
                    <circle cx="19" cy="19.5" r="4.2" stroke="#ffffff" stroke-width="2"/>
                    {{-- key stem --}}
                    <path d="M22.4 22.6l6.4 6.4M26 26l2 2M28.5 23.5l2 2" stroke="#ffffff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </td>
        </tr>
    </table>
</div>
@endsection

@section('email-content')
@php $locale = $locale ?? app()->getLocale(); @endphp

{{-- ── BADGE ────────────────────────────────────────────── --}}
<div style="margin:0 0 18px;text-align:center;">
    <span style="display:inline-block;padding:7px 18px;border-radius:999px;background:#ede9fe;color:#5b21b6;font-size:12px;font-weight:800;letter-spacing:0.07em;text-transform:uppercase;">
        {{ $badge }}
    </span>
</div>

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

{{-- ── RESET BUTTON CARD ────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 22px;background:#f5f3ff;border:2px solid #c4b5fd;border-radius:22px;">
    <tr>
        <td style="padding:26px 20px;text-align:center;">
            <div style="margin:0 0 16px;color:#7c3aed;font-size:11px;font-weight:800;letter-spacing:0.12em;text-transform:uppercase;">
                {{ $actionText }}
            </div>
            <a href="{{ $resetUrl }}"
               style="display:inline-block;min-width:240px;padding:15px 30px;border-radius:999px;background-color:#7c3aed;background-image:linear-gradient(135deg,#6d28d9 0%,#7c3aed 55%,#8b5cf6 100%);color:#ffffff;text-decoration:none;text-align:center;font-size:15px;font-weight:800;">
                {{ $actionText }}
            </a>
        </td>
    </tr>
</table>

{{-- ── HIGHLIGHTS ───────────────────────────────────────── --}}
@if (! empty($highlights))
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 22px;">
        <tr>
            @php
                $hlIcons = [
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto 8px;"><path d="M13 2L4.5 12.5h6l-1.5 9L18 11h-6l1-9Z" stroke="#7c3aed" stroke-width="1.8" stroke-linejoin="round"/></svg>',
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto 8px;"><rect x="5" y="10.5" width="14" height="9" rx="2" stroke="#7c3aed" stroke-width="1.8"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5" stroke="#7c3aed" stroke-width="1.8" stroke-linecap="round"/></svg>',
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto 8px;"><path d="M12 3l7 3v5c0 4.5-3 8-7 9C5 19 2 15.5 2 11V6l10-3Z" stroke="#7c3aed" stroke-width="1.8" stroke-linejoin="round"/><path d="M8.5 12l2.5 2.5 4-4" stroke="#7c3aed" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                ];
            @endphp
            @foreach ((array) $highlights as $hi => $highlight)
                <td style="width:33.33%;padding:0 4px;vertical-align:top;">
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

{{-- ── EXPIRES STRIP ────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px;border-radius:14px;background:#fffbeb;border:1px solid #fde68a;">
    <tr>
        <td style="padding:13px 16px;color:#92400e;font-size:14px;line-height:1.7;text-align:center;font-weight:700;">
            &#x23F0; &nbsp;{{ $expiresText }}
        </td>
    </tr>
</table>

{{-- ── PASSWORD TIP ─────────────────────────────────────── --}}
<p style="margin:0 0 16px;color:#4b5563;font-size:14px;line-height:1.75;text-align:center;">
    {{ $passwordTip }}
</p>

{{-- ── IGNORE NOTICE ────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 18px;border-radius:14px;background:#f8fafc;border:1px solid #e2e8f0;">
    <tr>
        <td style="padding:14px 16px;color:#64748b;font-size:13px;line-height:1.75;text-align:center;">
            {{ $ignoreText }}
        </td>
    </tr>
</table>

{{-- ── SUPPORT LINK ─────────────────────────────────────── --}}
<p style="margin:0;font-size:14px;line-height:1.75;color:#4b5563;text-align:center;">
    {{ $supportLabel }}:
    <a href="{{ $supportUrl }}" style="color:#7c3aed;text-decoration:underline;font-weight:600;">{{ $supportUrl }}</a>
</p>

@endsection
