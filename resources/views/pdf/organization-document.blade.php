<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<style>
@page { margin: 0; size: A4; }
* { box-sizing: border-box; margin: 0; padding: 0; }
body {
    background: #ffffff;
    font-family: "DejaVu Sans", sans-serif;
    font-size: 11px;
    color: #1e293b;
    line-height: 1.5;
}
.page { padding: 44px 52px 36px; }
.header-table { width: 100%; border-collapse: collapse; }
.header-meta-td { text-align: right; vertical-align: top; }
.logo-img { display: block; height: 26px; width: auto; }
.logo-text { font-size: 17px; font-weight: 800; color: #0f172a; }
.meta-label { font-size: 9px; color: #94a3b8; letter-spacing: 0.06em; text-transform: uppercase; }
.meta-value { font-size: 10px; color: #334155; font-weight: 700; }
.divider { border: none; border-top: 1px solid #e2e8f0; margin: 18px 0; }
.doc-title { font-size: 19px; font-weight: 800; color: #0f172a; }
.doc-number { font-size: 12px; color: #475569; margin-top: 4px; }
.parties { width: 100%; border-collapse: collapse; margin-top: 18px; }
.parties td { width: 50%; vertical-align: top; padding-right: 16px; }
.party-title { font-size: 9px; color: #94a3b8; letter-spacing: 0.06em; text-transform: uppercase; margin-bottom: 6px; }
.party-line { font-size: 10.5px; color: #334155; }
.party-line strong { color: #0f172a; }
.items { width: 100%; border-collapse: collapse; margin-top: 20px; }
.items th, .items td { border: 1px solid #e2e8f0; padding: 8px 10px; font-size: 10.5px; }
.items th { background: #f8fafc; text-align: left; font-weight: 700; color: #0f172a; }
.items td.num { text-align: right; white-space: nowrap; }
.totals { width: 60%; border-collapse: collapse; margin-top: 12px; margin-left: 40%; }
.totals td { padding: 5px 10px; font-size: 11px; }
.totals td.label { color: #475569; }
.totals td.value { text-align: right; font-weight: 700; color: #0f172a; white-space: nowrap; }
.totals tr.grand td { border-top: 1px solid #cbd5e1; font-size: 12.5px; }
.note { margin-top: 18px; font-size: 10.5px; color: #475569; }
.signatures { width: 100%; border-collapse: collapse; margin-top: 42px; }
.signatures td { width: 50%; padding-right: 24px; vertical-align: top; }
.sign-line { border-top: 1px solid #94a3b8; margin-top: 34px; padding-top: 6px; font-size: 10px; color: #64748b; }
.footer { margin-top: 30px; font-size: 9.5px; color: #94a3b8; }
</style>
</head>
<body>
<div class="page">
    <table class="header-table">
        <tr>
            <td>
                @if ($logoAvailable)
                    <img class="logo-img" src="{{ $logoPath }}" alt="">
                @else
                    <div class="logo-text">{{ config('app.name') }}</div>
                @endif
            </td>
            <td class="header-meta-td">
                <div class="meta-label">{{ __('organization.documents.date', [], $locale) }}</div>
                <div class="meta-value">{{ $invoice['issued_at'] }}</div>
            </td>
        </tr>
    </table>

    <hr class="divider">

    <div class="doc-title">{{ $documentTitle }}</div>
    <div class="doc-number">{{ __('organization.documents.number', ['number' => $documentNumber], $locale) }}</div>

    <table class="parties">
        <tr>
            <td>
                <div class="party-title">{{ __('organization.documents.supplier', [], $locale) }}</div>
                @if ($seller)
                    <div class="party-line"><strong>{{ $seller['legal_name'] }}</strong></div>
                    <div class="party-line">{{ __('organization.documents.tin', [], $locale) }}: {{ $seller['tin'] }}</div>
                    <div class="party-line">{{ __('organization.documents.address', [], $locale) }}: {{ $seller['legal_address'] }}</div>
                    <div class="party-line">{{ __('organization.documents.bank', [], $locale) }}: {{ $seller['bank_name'] }}</div>
                    <div class="party-line">{{ __('organization.documents.bank_mfo', [], $locale) }}: {{ $seller['bank_mfo'] }}</div>
                    <div class="party-line">{{ __('organization.documents.bank_account', [], $locale) }}: {{ $seller['bank_account'] }}</div>
                    <div class="party-line">{{ __('organization.documents.director', [], $locale) }}: {{ $seller['director_name'] }}</div>
                    <div class="party-line">{{ $supportUrl }}</div>
                @else
                    <div class="party-line"><strong>{{ config('app.name') }}</strong></div>
                    <div class="party-line">{{ $supportUrl }}</div>
                @endif
            </td>
            <td>
                <div class="party-title">{{ __('organization.documents.customer', [], $locale) }}</div>
                <div class="party-line"><strong>{{ $profile['legal_name'] ?? $organization['name'] }}</strong></div>
                @if ($profile)
                    <div class="party-line">{{ __('organization.documents.tin', [], $locale) }}: {{ $profile['tin'] }}</div>
                    <div class="party-line">{{ __('organization.documents.address', [], $locale) }}: {{ $profile['legal_address'] }}</div>
                    <div class="party-line">{{ __('organization.documents.bank', [], $locale) }}: {{ $profile['bank_name'] }}</div>
                    <div class="party-line">{{ __('organization.documents.bank_mfo', [], $locale) }}: {{ $profile['bank_mfo'] }}</div>
                    <div class="party-line">{{ __('organization.documents.bank_account', [], $locale) }}: {{ $profile['bank_account'] }}</div>
                    <div class="party-line">{{ __('organization.documents.director', [], $locale) }}: {{ $profile['director_name'] }}</div>
                @else
                    <div class="party-line">{{ $organization['region'] }}, {{ $organization['district'] }}</div>
                    <div class="party-line">{{ $organization['phone'] }}</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="items">
        <tr>
            <th>{{ __('organization.documents.description', [], $locale) }}</th>
            <th style="width:70px">{{ __('organization.documents.quantity', [], $locale) }}</th>
            <th style="width:110px">{{ __('organization.documents.unit_price', [], $locale) }}</th>
            <th style="width:120px">{{ __('organization.documents.total', [], $locale) }}</th>
        </tr>
        <tr>
            <td>{{ __('organization.documents.line_item', ['seats' => $invoice['seats'], 'months' => $invoice['duration_months']], $locale) }}</td>
            <td class="num">{{ $invoice['seats'] }}</td>
            <td class="num">{{ $invoice['unit_price'] }}</td>
            <td class="num">{{ $invoice['total'] }} {{ $invoice['currency'] }}</td>
        </tr>
    </table>

    <table class="totals">
        <tr>
            <td class="label">{{ __('organization.documents.subtotal', [], $locale) }}</td>
            <td class="value">{{ $invoice['subtotal'] }} {{ $invoice['currency'] }}</td>
        </tr>
        <tr>
            <td class="label">{{ __('organization.documents.vat', ['rate' => $invoice['vat_rate']], $locale) }}</td>
            <td class="value">{{ $invoice['vat'] }} {{ $invoice['currency'] }}</td>
        </tr>
        <tr class="grand">
            <td class="label">{{ __('organization.documents.total', [], $locale) }}</td>
            <td class="value">{{ $invoice['total'] }} {{ $invoice['currency'] }}</td>
        </tr>
    </table>

    @if ($bodyText)
        <div class="note">{{ $bodyText }}</div>
    @endif

    @if ($dueLine)
        <div class="note">{{ $dueLine }}</div>
    @endif

    @if ($invoice['payment_reference'])
        <div class="note">{{ __('organization.documents.payment_reference', [], $locale) }}: {{ $invoice['payment_reference'] }}</div>
    @endif

    <table class="signatures">
        <tr>
            <td>
                <div class="sign-line">{{ __('organization.documents.signature_supplier', [], $locale) }}</div>
            </td>
            <td>
                <div class="sign-line">{{ __('organization.documents.signature_customer', [], $locale) }}</div>
            </td>
        </tr>
    </table>

    <div class="footer">{{ config('app.name') }} — {{ $supportUrl }}</div>
</div>
</body>
</html>
