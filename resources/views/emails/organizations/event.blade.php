@extends('emails.layouts.transactional')

@section('email-content')
    <h1 style="margin:0 0 14px; font-size:28px; line-height:1.25; color:#111827; font-weight:800;">
        {{ $headline }}
    </h1>

    <p style="margin:0 0 20px; font-size:16px; line-height:1.75; color:#374151;">
        {!! nl2br(e($intro)) !!}
    </p>

    <p style="margin:0 0 18px; text-align:center;">
        <a href="{{ $ctaUrl }}" style="display:inline-block; min-width:240px; padding:15px 24px; border-radius:999px; background:#2563eb; color:#ffffff; text-decoration:none; text-align:center; font-size:15px; line-height:1.2; font-weight:700;">
            {{ $ctaText }}
        </a>
    </p>

    <p style="margin:0; color:#475569; font-size:14px; line-height:1.7;">
        {{ $supportLabel }}:
        <a href="{{ $supportUrl }}" style="color:#2563eb; text-decoration:underline;">{{ $supportUrl }}</a>
    </p>
@endsection
