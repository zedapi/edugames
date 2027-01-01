{!! __('billing.receipt.email_subject', [], $locale) !!}
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

{!! __('billing.receipt.email_greeting', ['name' => $name ?? ''], $locale) !!}
{!! $emailConfirmation ?? __('billing.receipt.email_confirmation', ['plan' => $planName], $locale) !!}

{!! $heroCopy ?? __('billing.receipt.hero_copy', [], $locale) !!}

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
{!! __('billing.receipt.amount', [], $locale) !!}
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

  {!! $amount !!} {!! $currencyLabel ?? \App\Support\Money::currencyLabel($currency ?? null, $locale) !!}  [{!! __('billing.statuses.paid', [], $locale) !!}]
  {!! $resolvedAmountMeta ?? $planName !!}

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

  {!! __('billing.receipt.payment_id', [], $locale) !!}: {!! $paymentId !!}
  {!! __('billing.receipt.plan', [], $locale) !!}: {!! $planName !!}
  {!! __('billing.receipt.duration', [], $locale) !!}: {!! $duration !!}
  {!! __('billing.receipt.end_date', [], $locale) !!}: {!! $endDate !!}
  {!! __('billing.receipt.payment_method', [], $locale) !!}: {!! $paymentMethod !!}
  {!! __('billing.receipt.paid_at', [], $locale) !!}: {!! $paidAt !!}

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

{!! $note ?? __('billing.receipt.note', [], $locale) !!}

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━
{!! $securityTitle ?? __('billing.receipt.security_title', [], $locale) !!}
━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

  {!! $securityCopy ?? __('billing.receipt.security_copy', [], $locale) !!}
  {!! $securityWarning ?? __('billing.receipt.security_warning', [], $locale) !!}
  {!! $securityAction ?? __('billing.receipt.security_action', [], $locale) !!}

━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━

{!! $ctaText ?? __('billing.receipt.cta_dashboard', [], $locale) !!}: {!! $dashboardUrl !!}

{!! __('notifications.common.thanks_support', [], $locale) !!}

{!! __('billing.receipt.support', [], $locale) !!}: {!! $supportUrl !!}
@if (! empty($supportEmail))
{!! __('billing.receipt.support_email', [], $locale) !!}: {!! $supportEmail !!}
@endif
@if (! empty($telegramUrl))
Telegram: {!! $telegramUrl !!}
@endif
