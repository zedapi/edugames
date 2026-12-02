@extends('emails.layouts.transactional')

@section('email-header-extra')
<div style="margin-top:22px;text-align:center;">
    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto;">
        <tr>
            <td style="width:80px;height:80px;border-radius:50%;background:rgba(255,255,255,0.15);text-align:center;vertical-align:middle;">
                <svg width="44" height="44" viewBox="0 0 44 44" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                    <rect x="4" y="10" width="36" height="24" rx="4" fill="rgba(255,255,255,0.2)" stroke="rgba(255,255,255,0.9)" stroke-width="1.8"/>
                    <path d="M4 14l18 12 18-12" stroke="rgba(255,255,255,0.9)" stroke-width="1.8" stroke-linecap="round"/>
                    <circle cx="33" cy="33" r="10" fill="#5b21b6" stroke="rgba(255,255,255,0.6)" stroke-width="2"/>
                    <path d="M28.5 33.5l3 3 5.5-5.5" stroke="white" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </td>
        </tr>
    </table>
</div>
@endsection

@section('email-content')
@php
    $locale = $locale ?? app()->getLocale();
    $steps = is_array($steps ?? null) ? $steps : [];
@endphp

<h1 style="margin:0 0 14px;font-size:22px;line-height:1.3;font-weight:800;color:#0f172a;text-align:center;">
    {{ $headline }}
</h1>

<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#334155;">{{ $greeting }}</p>

<p style="margin:0 0 18px;font-size:15px;line-height:1.6;color:#334155;">{{ $intro }}</p>

@if ($steps !== [])
<p style="margin:0 0 10px;font-size:14px;line-height:1.6;color:#475569;font-weight:600;">{{ $stepsIntro }}</p>

<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 22px;">
    @foreach ($steps as $i => $step)
    <tr>
        <td style="width:28px;padding:0 0 10px;vertical-align:top;">
            <table role="presentation" cellspacing="0" cellpadding="0">
                <tr>
                    <td style="width:22px;height:22px;border-radius:50%;background:#ede9fe;color:#5b21b6;font-size:12px;font-weight:700;text-align:center;vertical-align:middle;">
                        {{ $i + 1 }}
                    </td>
                </tr>
            </table>
        </td>
        <td style="padding:0 0 10px;font-size:14px;line-height:1.6;color:#334155;">{{ $step }}</td>
    </tr>
    @endforeach
</table>
@endif

<p style="margin:0 0 24px;text-align:center;">
    <a href="{{ $ctaUrl }}"
       style="display:inline-block;max-width:100%;box-sizing:border-box;padding:15px 24px;border-radius:999px;background:#2563eb;color:#ffffff;text-decoration:none;text-align:center;font-size:15px;font-weight:700;letter-spacing:0.01em;">
        {{ $ctaText }} &nbsp;&#x2192;
    </a>
</p>

<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 18px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:18px;">
    <tr>
        <td style="padding:16px 18px;font-size:13px;line-height:1.6;color:#475569;">
            {{ $addressNote }}
            @if (! empty($supportUrl))
            <br>
            <a href="{{ $supportUrl }}" style="color:#2563eb;text-decoration:none;font-weight:600;">{{ $supportLabel }}</a>
            @endif
        </td>
    </tr>
</table>

<p style="margin:0;font-size:13px;line-height:1.6;color:#64748b;text-align:center;">{{ $ignoreText }}</p>
@endsection
