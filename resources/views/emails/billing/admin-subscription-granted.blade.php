@extends('emails.layouts.transactional')

@section('email-content')
    <div style="margin:0 0 16px;">
        <span style="display:inline-block; padding:8px 14px; border-radius:999px; background:#ecfdf3; color:#027a48; font-size:12px; line-height:1.2; font-weight:800; letter-spacing:0.05em; text-transform:uppercase;">
            {{ $badge }}
        </span>
    </div>

    <h1 style="margin:0 0 14px; font-size:30px; line-height:1.22; color:#111827; font-weight:800;">
        {{ $headline }}
    </h1>

    <p style="margin:0 0 12px; font-size:16px; line-height:1.7; color:#374151;">
        {{ $greeting }}
    </p>

    <p style="margin:0 0 18px; font-size:16px; line-height:1.75; color:#374151;">
        {{ $intro }}
    </p>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 18px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:18px;">
        <tr>
            <td style="padding:14px 16px; color:#0f172a; font-size:14px; line-height:1.8; font-weight:700;">
                @if (filled($paymentLine))
                    <div style="margin:0 0 6px;">{{ $paymentLine }}</div>
                @endif
                <div>{{ $periodLine }}</div>
            </td>
        </tr>
    </table>

    <p style="margin:0 0 16px; color:#475569; font-size:15px; line-height:1.75;">
        {{ $note }}
    </p>

    <p style="margin:0 0 18px; text-align:center;">
        <a href="{{ $paymentsUrl }}" style="display:inline-block; min-width:240px; padding:15px 24px; border-radius:999px; background:#2563eb; color:#ffffff; text-decoration:none; text-align:center; font-size:15px; line-height:1.2; font-weight:700;">
            {{ $ctaText }}
        </a>
    </p>

    <p style="margin:0 0 12px; color:#475569; font-size:14px; line-height:1.7;">
        {{ $thanks }}
    </p>

    <p style="margin:0; color:#475569; font-size:14px; line-height:1.7;">
        {{ $supportLabel }}:
        <a href="{{ $supportUrl }}" style="color:#2563eb; text-decoration:underline;">{{ $supportUrl }}</a>
    </p>
@endsection
