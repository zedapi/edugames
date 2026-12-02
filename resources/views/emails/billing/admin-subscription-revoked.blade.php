@extends('emails.layouts.transactional')

@section('email-content')
    <h1 style="margin:0 0 14px; font-size:30px; line-height:1.22; color:#111827; font-weight:800;">
        {{ $headline }}
    </h1>

    <p style="margin:0 0 12px; font-size:16px; line-height:1.7; color:#374151;">
        {{ $greeting }}
    </p>

    <p style="margin:0 0 18px; font-size:16px; line-height:1.75; color:#374151;">
        {{ $body }}
    </p>

    <p style="margin:0 0 18px; text-align:center;">
        <a href="{{ $pricingUrl }}" style="display:inline-block; min-width:220px; padding:15px 24px; border-radius:999px; background:#2563eb; color:#ffffff; text-decoration:none; text-align:center; font-size:15px; line-height:1.2; font-weight:700;">
            {{ $ctaText }}
        </a>
    </p>

    <p style="margin:0; color:#475569; font-size:14px; line-height:1.7;">
        {{ $supportLabel }}:
        <a href="{{ $supportUrl }}" style="color:#2563eb; text-decoration:underline;">{{ $supportUrl }}</a>
    </p>
@endsection
