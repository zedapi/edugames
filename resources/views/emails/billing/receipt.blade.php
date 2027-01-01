@extends('emails.layouts.transactional')

@section('email-content')
@php
    $locale = $locale ?? app()->getLocale();
    // The receipt service states the unit the payment row carries; a caller that renders
    // this view without it falls back to the soum label, which is what every such caller
    // meant before a second currency existed.
    $currencyLabel ??= \App\Support\Money::currencyLabel($currency ?? null, $locale);

    $emailTitle = __('billing.receipt.email_title', [], $locale);
    $emailSubtitle ??= __('billing.receipt.email_subtitle', [], $locale);
    $sslLabel = __('billing.receipt.ssl_label', [], $locale);

    $receiptRows = array_values(array_filter([
        [
            'icon' => 'receipt',
            'label' => __('billing.receipt.payment_id', [], $locale),
            'value' => $paymentId ?? '',
            'mono' => true,
        ],
        [
            'icon' => 'clock',
            'label' => __('billing.receipt.paid_at', [], $locale),
            'value' => $paidAt ?? '',
            'mono' => false,
        ],
        [
            'icon' => 'arrows',
            'label' => __('billing.receipt.payment_method', [], $locale),
            'value' => $paymentMethod ?? '',
            'mono' => false,
        ],
        [
            'icon' => 'timer',
            'label' => __('billing.receipt.end_date', [], $locale),
            'value' => $endDate ?? '',
            'mono' => false,
        ],
    ], fn($row) => $row['value'] !== ''));

    $iconSvg = static function (string $name): string {
        $base = 'width="18" height="18" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;"';
        return match ($name) {
            'receipt' => '<svg '.$base.'><path d="M7 7h10M7 12h10M7 16.5h6" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/><path d="M6 3.75h12a.5.5 0 0 1 .5.5V20.5l-3-2-3.5 2-3.5-2-3 2V4.25a.5.5 0 0 1 .5-.5Z" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/></svg>',
            'clock'   => '<svg '.$base.'><circle cx="12" cy="12" r="8.25" stroke="#fff" stroke-width="1.8"/><path d="M12 7.5V12L15 14" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'arrows'  => '<svg '.$base.'><path d="M5 12.5l3-3-3-3M19 11.5l-3 3 3 3" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M8 9.5h8a2 2 0 0 1 2 2v0M16 14.5H8a2 2 0 0 1-2-2v0" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/></svg>',
            'timer'   => '<svg '.$base.'><circle cx="12" cy="13" r="7.25" stroke="#fff" stroke-width="1.8"/><path d="M12 9.5V13l2.5 2" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M9.5 3.5h5M12 3.5V6" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/></svg>',
            default   => '<svg '.$base.'><circle cx="12" cy="12" r="8.25" stroke="#fff" stroke-width="1.8"/></svg>',
        };
    };
@endphp

<p style="margin:0 0 18px;font-size:16px;line-height:1.75;color:#374151;">
    {{ __('billing.receipt.email_greeting', ['name' => $name ?? ''], $locale) }}
</p>

{{-- ── TEST MODE ─────────────────────────────────────────── --}}
@if (!empty($isTestMode))
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px;border-radius:14px;background:#fff7ed;border:1px solid #fed7aa;">
        <tr>
            <td style="padding:12px 16px;color:#9a3412;font-size:13px;line-height:1.7;text-align:center;font-weight:700;">
                &#x1F9EA; &nbsp;{{ $sandboxBadge ?? 'Sandbox Test' }}
            </td>
        </tr>
    </table>
@endif

{{-- ── HERO: BIG GREEN CHECKMARK ────────────────────────── --}}
<div style="text-align:center;padding:26px 0 24px;">
    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 auto 18px;">
        <tr>
            <td style="width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,#22c55e 0%,#16a34a 100%);text-align:center;vertical-align:middle;">
                <svg width="40" height="40" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                    <path d="M5 12.4L10.2 17.5L19.5 7" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </td>
        </tr>
    </table>

    <h1 style="margin:0 0 10px;font-size:26px;line-height:1.2;color:#0f172a;font-weight:800;letter-spacing:-0.01em;">
        {{ $emailTitle }}
    </h1>
    <p style="margin:0 auto;font-size:14px;line-height:1.75;color:#64748b;max-width:380px;">
        {{ $emailSubtitle }}
    </p>
</div>

{{-- ── AMOUNT CARD ───────────────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:20px;">
    <tr>
        <td style="padding:18px 20px;">
            <table role="presentation" cellspacing="0" cellpadding="0" width="100%">
                <tr>
                    <td style="width:50px;vertical-align:top;">
                        <table role="presentation" cellspacing="0" cellpadding="0">
                            <tr>
                                <td style="width:48px;height:48px;border-radius:14px;background:#22c55e;text-align:center;vertical-align:middle;">
                                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="display:block;margin:0 auto;">
                                        <path d="M7 7h10M7 12h10M7 16.5h6" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/>
                                        <path d="M6 3.75h12a.5.5 0 0 1 .5.5V20.5l-3-2-3.5 2-3.5-2-3 2V4.25a.5.5 0 0 1 .5-.5Z" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/>
                                    </svg>
                                </td>
                            </tr>
                        </table>
                    </td>
                    <td style="padding-left:14px;vertical-align:top;">
                        <div style="color:#64748b;font-size:12px;font-weight:600;margin-bottom:4px;letter-spacing:0.02em;">
                            {{ __('billing.receipt.amount', [], $locale) }}
                        </div>
                        <div style="color:#0f172a;font-size:28px;font-weight:800;line-height:1.1;letter-spacing:-0.02em;">
                            {{ $amount }} <span style="font-size:20px;font-weight:700;">{{ $currencyLabel }}</span>
                        </div>
                        <div style="color:#16a34a;font-size:13px;font-weight:700;margin-top:5px;letter-spacing:0.01em;">
                            {{ $amountMeta ?? '' }}
                        </div>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>

{{-- ── PAYMENT DETAIL ROWS ───────────────────────────────── --}}
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 22px;border:1px solid #e8f0f8;border-radius:20px;overflow:hidden;background:#ffffff;">
    @foreach ($receiptRows as $row)
        <tr>
            <td style="padding:13px 16px;border-bottom:{{ $loop->last ? '0' : '1px solid #f0f5fa' }};vertical-align:middle;">
                <table role="presentation" cellspacing="0" cellpadding="0">
                    <tr>
                        <td style="width:34px;height:34px;border-radius:50%;background:#22c55e;text-align:center;vertical-align:middle;">
                            {!! $iconSvg($row['icon']) !!}
                        </td>
                        <td style="padding-left:10px;color:#64748b;font-size:13px;font-weight:600;vertical-align:middle;white-space:nowrap;">
                            {{ $row['label'] }}
                        </td>
                    </tr>
                </table>
            </td>
            <td align="right" style="padding:13px 16px;border-bottom:{{ $loop->last ? '0' : '1px solid #f0f5fa' }};vertical-align:middle;color:#0f172a;font-size:14px;font-weight:700;">
                @if ($row['mono'])
                    <code style="display:inline-block;padding:4px 10px;border-radius:8px;background:#f1f5f9;color:#0f172a;font-family:Consolas,Menlo,monospace;font-size:12px;font-weight:700;letter-spacing:0.05em;">{{ $row['value'] }}</code>
                @else
                    {{ $row['value'] }}
                @endif
            </td>
        </tr>
    @endforeach
</table>

{{-- ── CTA BUTTON ────────────────────────────────────────── --}}
<p style="margin:0 0 22px;text-align:center;">
    <a href="{{ $dashboardUrl }}"
       style="display:inline-block;min-width:260px;padding:15px 30px;border-radius:999px;background:linear-gradient(135deg,#22c55e 0%,#16a34a 100%);color:#ffffff;text-decoration:none;text-align:center;font-size:15px;font-weight:700;letter-spacing:0.01em;">
        {{ $ctaText }}
    </a>
</p>

{{-- ── SSL FOOTER ────────────────────────────────────────── --}}
<p style="margin:0;text-align:center;color:#94a3b8;font-size:12px;font-weight:600;letter-spacing:0.02em;">
    {{ $sslLabel }}
</p>

<p style="margin:18px 0 0;text-align:center;color:#64748b;font-size:13px;line-height:1.7;">
    {{ __('notifications.common.thanks_support', [], $locale) }}
</p>

@endsection
