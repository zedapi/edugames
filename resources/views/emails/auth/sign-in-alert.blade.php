@extends('emails.layouts.transactional')

@section('email-content')
    <div style="margin:0 0 16px;">
        <span style="display:inline-block; padding:8px 14px; border-radius:999px; background:#fff7ed; color:#c2410c; font-size:12px; line-height:1.2; font-weight:800; letter-spacing:0.05em; text-transform:uppercase;">
            {{ $badge }}
        </span>
    </div>

    <h1 style="margin:0 0 14px; font-size:28px; line-height:1.25; color:#111827; font-weight:800;">
        {{ $headline }}
    </h1>

    <p style="margin:0 0 12px; font-size:16px; line-height:1.7; color:#374151;">
        {{ $greeting }}
    </p>

    <p style="margin:0 0 18px; font-size:16px; line-height:1.75; color:#374151;">
        {{ $intro }}
    </p>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 20px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:18px;">
        @foreach ($rows as $row)
            @continue(trim((string) $row['value']) === '')
            <tr>
                <td style="padding:12px 16px; border-bottom:{{ $loop->last ? 'none' : '1px solid #e2e8f0' }}; font-size:13px; line-height:1.5; color:#64748b; font-weight:700; white-space:nowrap;">
                    {{ $row['label'] }}
                </td>
                <td style="padding:12px 16px; border-bottom:{{ $loop->last ? 'none' : '1px solid #e2e8f0' }}; font-size:14px; line-height:1.6; color:#0f172a; font-weight:600; text-align:right;">
                    {{ $row['value'] }}
                </td>
            </tr>
        @endforeach
    </table>

    <p style="margin:0 0 16px; font-size:15px; line-height:1.75; color:#475569;">
        {{ $recognizedText }}
    </p>

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 22px; background:#fff7ed; border:1px solid #fdba74; border-radius:18px;">
        <tr>
            <td style="padding:14px 16px; color:#9a3412; font-size:14px; line-height:1.7; font-weight:700;">
                {{ $securityNotice }}
            </td>
        </tr>
    </table>

    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto;">
        <tr>
            <td style="border-radius:14px; background-color:#2563eb;">
                <a href="{{ $ctaUrl }}" style="display:inline-block; padding:13px 28px; font-size:15px; font-weight:700; color:#ffffff; text-decoration:none; border-radius:14px;">
                    {{ $ctaText }}
                </a>
            </td>
        </tr>
    </table>
@endsection
