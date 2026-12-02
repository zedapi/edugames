<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<style>
@page {
    margin: 0;
    size: A4;
}
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    margin: 0;
    padding: 0;
    background: #ffffff;
    font-family: "DejaVu Sans", sans-serif;
    font-size: 12px;
    color: #0f172a;
    line-height: 1.5;
}

/* ── PAGE LAYOUT ─────────────────────────────────────────── */
.page {
    padding: 40px 48px 32px;
}

/* ── HEADER ──────────────────────────────────────────────── */
.header-table { width: 100%; border-collapse: collapse; }
.header-logo-td { vertical-align: top; }
.header-meta-td { text-align: right; vertical-align: top; }

.logo-img   { display: block; height: 28px; width: auto; }
.logo-text  { font-size: 19px; font-weight: 700; color: #0f172a; }

.meta-label { font-size: 10px; font-weight: 600; color: #64748b; letter-spacing: 0.04em; text-transform: uppercase; }
.meta-value { font-size: 12px; color: #0f172a; font-weight: 600; }

/* ── DIVIDER ─────────────────────────────────────────────── */
.divider-thick {
    border: none;
    border-top: 2px solid #0f172a;
    margin: 16px 0 24px;
}

/* ── DOCUMENT TITLE ──────────────────────────────────────── */
.doc-title {
    font-size: 26px;
    font-weight: 700;
    color: #0f172a;
    vertical-align: middle;
}
.doc-subtitle {
    font-size: 12px;
    color: #64748b;
    margin-top: 6px;
}

/* ── STATUS BADGE ────────────────────────────────────────── */
.status-badge {
    display: inline-block;
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 4px;
    color: #16a34a;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    padding: 3px 10px;
    margin-left: 16px;
    vertical-align: middle;
}
.status-test {
    display: inline-block;
    background: #fff7ed;
    border: 1px solid #fed7aa;
    border-radius: 4px;
    color: #9a3412;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    padding: 3px 10px;
    margin-left: 8px;
    vertical-align: middle;
}

/* ── PARTIES ─────────────────────────────────────────────── */
.parties { width: 100%; border-collapse: collapse; margin-top: 24px; }
.parties td { width: 50%; vertical-align: top; padding-right: 24px; }
.party-title { font-size: 10px; font-weight: 600; color: #64748b; letter-spacing: 0.04em; text-transform: uppercase; margin-bottom: 6px; }
.party-name { font-size: 13px; font-weight: 700; color: #0f172a; }
.party-line { font-size: 11px; color: #475569; }

/* ── AMOUNT BLOCK ────────────────────────────────────────── */
.amount-block {
    margin: 24px 0;
    padding: 16px 20px;
    background: #f8fafc;
    border-left: 3px solid #0f172a;
}
.amount-label     { font-size: 10px; color: #64748b; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 4px; }
.amount-figure    { font-size: 26px; font-weight: 700; color: #0f172a; line-height: 1.1; }
.amount-currency  { font-size: 15px; font-weight: 600; color: #475569; }
.amount-meta      { font-size: 11px; color: #64748b; margin-top: 4px; }

/* ── INFO TABLE ──────────────────────────────────────────── */
.info-table {
    width: 100%;
    border-collapse: collapse;
    margin: 24px 0;
}
.info-table tr { border-bottom: 1px solid #e2e8f0; }
.info-label-td {
    padding: 10px 12px 10px 0;
    color: #64748b;
    font-size: 11px;
    font-weight: 500;
    width: 44%;
    vertical-align: top;
}
.info-value-td {
    padding: 10px 0;
    color: #0f172a;
    font-size: 12px;
    font-weight: 600;
    text-align: right;
    vertical-align: top;
    word-wrap: break-word;
}
.mono-val {
    font-family: "Courier New", monospace;
    font-size: 11px;
    letter-spacing: 0.02em;
}

/* ── NOTE BLOCK ──────────────────────────────────────────── */
.note-block {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
    padding: 14px 18px;
    margin-bottom: 16px;
    font-size: 11px;
    color: #475569;
    line-height: 1.6;
}
.note-title {
    font-size: 10px;
    font-weight: 700;
    color: #0f172a;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    margin-bottom: 8px;
}
.note-list { width: 100%; border-collapse: collapse; }
.note-bullet-td { width: 14px; vertical-align: top; padding: 2px 0; color: #94a3b8; }
.note-text-td { vertical-align: top; padding: 2px 0; }
.note-alert {
    color: #b91c1c;
    font-weight: 600;
}

/* ── PAGE FOOTER ─────────────────────────────────────────── */
.footer {
    border-top: 1px solid #e2e8f0;
    padding-top: 14px;
}
.footer-table { width: 100%; border-collapse: collapse; }
.footer-left-td {
    vertical-align: top;
    font-size: 10px;
    color: #64748b;
    line-height: 1.6;
}
.footer-right-td {
    text-align: right;
    vertical-align: top;
    font-size: 10px;
    color: #64748b;
    line-height: 1.6;
    padding-left: 32px;
}
.footer-brand {
    font-size: 11px;
    font-weight: 700;
    color: #0f172a;
    display: block;
    margin-bottom: 2px;
}
</style>
</head>
<body>

@php
    $locale = $locale ?? app()->getLocale();
    $currencyLabel ??= __('pricing.currency_label', [], $locale);
    $isActivation ??= false;
    $seller ??= null;
    $buyer ??= null;
    $documentRole ??= null;
    $providerReference ??= null;
    $periodStarts ??= '';
    $priceLine ??= '';
    $footerNote ??= null;
    $security ??= ['title' => '', 'points' => [], 'alert' => ''];

    $logoDarkPath  = public_path('images/logo/logo-b.png');
    $logoSvgDark   = public_path('images/logo/logo-b.svg');
    $useLogoPath   = is_file($logoDarkPath) ? $logoDarkPath
                   : (is_file($logoSvgDark) ? $logoSvgDark : null);

    // The reference and the date identify the document, so they are stated once, in the header.
    $rows = [
        [
            'label' => __('billing.receipt.'.($isActivation ? 'activation_method' : 'payment_method'), [], $locale),
            'value' => $receipt['payment_method'],
            'mono' => false,
        ],
        ['label' => __('billing.receipt.provider_reference', [], $locale), 'value' => (string) $providerReference, 'mono' => true],
        ['label' => __('billing.receipt.plan', [], $locale), 'value' => $receipt['plan'], 'mono' => false],
        // The hero figure is dropped on an activation, so the price is stated here instead.
        ['label' => __('billing.receipt.price', [], $locale), 'value' => $isActivation ? $priceLine : '', 'mono' => false],
        ['label' => __('billing.receipt.duration', [], $locale), 'value' => $receipt['duration'], 'mono' => false],
        // Printed only when access opens on a different day from the document, which is what
        // made a stacked grant read as twice its term.
        [
            'label' => __('billing.receipt.access_starts', [], $locale),
            'value' => ($periodStarts !== '' && $periodStarts !== substr((string) $receipt['paid_at'], 0, 10)) ? $periodStarts : '',
            'mono' => false,
        ],
        ['label' => __('billing.receipt.end_date', [], $locale), 'value' => $receipt['end_date'], 'mono' => false],
    ];
    $rows = array_values(array_filter($rows, fn($r) => $r['value'] !== ''));
@endphp

<div class="page">

    {{-- ── HEADER ────────────────────────────────────────── --}}
    <table class="header-table">
        <tr>
            <td class="header-logo-td">
                @if ($useLogoPath)
                    <img src="{{ $useLogoPath }}" alt="EduGames.uz" class="logo-img">
                @else
                    <span class="logo-text">EduGames.uz</span>
                @endif
            </td>
            <td class="header-meta-td">
                <div class="meta-label">{{ __('billing.receipt.'.($isActivation ? 'document_id' : 'payment_id'), [], $locale) }}</div>
                <div class="meta-value mono-val">{{ $receipt['payment_id'] }}</div>
                <div class="meta-label" style="margin-top:6px;">{{ __('billing.receipt.paid_at', [], $locale) }}</div>
                <div class="meta-value">{{ $receipt['paid_at'] }}</div>
            </td>
        </tr>
    </table>

    <hr class="divider-thick">

    {{-- ── DOCUMENT TITLE + STATUS ─────────────────────── --}}
    <div>
        <span class="doc-title">{{ $documentTitle }}</span>
        <span class="status-badge">{{ $documentStatus }}</span>
        @if (!empty($isTestMode))
            <span class="status-test">{{ $sandboxBadge }}</span>
        @endif
    </div>
    <div class="doc-subtitle">{{ $documentSubtitle }}</div>

    {{-- ── PARTIES ─────────────────────────────────────── --}}
    @if ($seller || $buyer)
        <table class="parties">
            <tr>
                <td>
                    @if ($seller)
                        <div class="party-title">{{ $seller['title'] }}</div>
                        <div class="party-name">{{ $seller['name'] }}</div>
                        @foreach ($seller['lines'] as $line)
                            <div class="party-line">{{ $line }}</div>
                        @endforeach
                    @endif
                </td>
                <td>
                    @if ($buyer)
                        <div class="party-title">{{ $buyer['title'] }}</div>
                        <div class="party-name">{{ $buyer['name'] }}</div>
                        @foreach ($buyer['lines'] as $line)
                            <div class="party-line">{{ $line }}</div>
                        @endforeach
                    @endif
                </td>
            </tr>
        </table>
    @endif

    {{-- ── AMOUNT ──────────────────────────────────────── --}}
    @unless ($isActivation)
        <div class="amount-block">
            <div class="amount-label">{{ __('billing.receipt.amount', [], $locale) }}</div>
            <div class="amount-figure">
                {{ $receipt['amount'] }}&nbsp;<span class="amount-currency">{{ $currencyLabel }}</span>
            </div>
            <div class="amount-meta">{{ $receipt['amount_meta'] }}</div>
        </div>
    @endunless

    {{-- ── DETAILS TABLE ───────────────────────────────── --}}
    <table class="info-table">
        @foreach ($rows as $row)
            <tr>
                <td class="info-label-td">{{ $row['label'] }}</td>
                <td class="info-value-td">
                    @if ($row['mono'])
                        <span class="mono-val">{{ $row['value'] }}</span>
                    @else
                        {{ $row['value'] }}
                    @endif
                </td>
            </tr>
        @endforeach
    </table>

    {{-- ── DOCUMENT ROLE ───────────────────────────────── --}}
    @if ($documentRole)
        <div class="note-block">
            <div class="note-title">{{ __('billing.receipt.document_role_title', [], $locale) }}</div>
            {{ $documentRole }}
        </div>
    @endif

    {{-- ── SECURITY NOTE ───────────────────────────────── --}}
    <div class="note-block">
        <div class="note-title">{{ $security['title'] }}</div>
        <table class="note-list">
            @foreach ($security['points'] as $point)
                <tr>
                    <td class="note-bullet-td">&#x2022;</td>
                    <td class="note-text-td">{{ $point }}</td>
                </tr>
            @endforeach
            <tr>
                <td class="note-bullet-td">&#x2022;</td>
                <td class="note-text-td note-alert">{{ $security['alert'] }}</td>
            </tr>
        </table>
    </div>

    {{-- ── FOOTER ──────────────────────────────────────── --}}
    <div class="footer">
        <table class="footer-table">
            <tr>
                <td class="footer-left-td">
                    <span class="footer-brand">EduGames.uz</span>
                    {{ $brandTagline }}<br>
                    edugames.uz
                </td>
                <td class="footer-right-td">
                    @if ($footerNote)
                        {{ $footerNote }}
                    @endif
                </td>
            </tr>
        </table>
    </div>

</div>{{-- /page --}}

</body>
</html>
