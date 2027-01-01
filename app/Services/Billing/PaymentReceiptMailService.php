<?php

namespace App\Services\Billing;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\User;
use App\Support\Billing\SchoolPurchase;
use App\Support\BrandAssets;
use App\Support\Localization;
use App\Support\Money;
use App\Support\OrganizationSupport;
use App\Support\SafeExternalFailure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Throwable;

class PaymentReceiptMailService
{
    public function send(Payment $payment, PaymentReceipt $receipt): bool
    {
        if (app()->environment('testing')) {
            return true;
        }

        $payment->loadMissing(['user', 'plan', 'provider']);
        $user = $payment->user;
        $plan = $payment->plan;
        $provider = $payment->provider;

        // `payments.user_id` is NOT NULL and the owner delete path is RESTRICT, so an absent payer
        // is a broken row rather than a state: no receipt is sent.
        if (! $user instanceof User || trim((string) $user->email) === '') {
            return false;
        }

        $locale = $receipt->locale ?: ($user->locale ?: app()->getLocale());
        $path = Storage::disk($receipt->disk)->path($receipt->path);

        if (! is_file($path)) {
            return false;
        }

        $planName = (string) data_get($receipt->data, 'plan', $plan?->name ?: __('billing.unknown_plan', [], $locale));
        $brandTagline = $this->translated('billing.receipt.brand_tagline', $locale, fallbackLiteral: 'Educational games and lesson materials — on one platform');
        $duration = (string) data_get($receipt->data, 'duration', '');
        $dashboardUrl = Localization::appAbsoluteUrl(Localization::path('/dashboard', $locale));
        $supportUrl = Localization::appAbsoluteUrl(Localization::path('/support', $locale));
        $heldNotice = app(PaymentReceiptService::class)->licenceHeldNotice($payment, $locale);
        $billedSchool = $this->schoolToOpen($payment, $user);
        $schoolReceived = SchoolPurchase::received()->message($locale);
        $schoolMessage = match (true) {
            $payment->organization_subscription_id === null => null,
            $heldNotice !== null => $heldNotice,
            $billedSchool === null => $schoolReceived,
            default => SchoolPurchase::fromPayment($payment)->message($locale),
        };

        $data = [
            'locale' => $locale,
            'payment' => $payment,
            'user' => $user,
            'receipt' => $receipt,
            'appName' => config('app.name', 'EduGames.uz'),
            'logoUrl' => BrandAssets::logoWhiteUrl(),
            'subject' => $this->translated('billing.receipt.email_subject', $locale, fallbackLiteral: 'Payment receipt'),
            'preheader' => $this->translated('billing.receipt.email_preheader', $locale, ['plan' => $planName], $planName.' activated.'),
            'footerText' => __('auth.mail.footer', [], $locale),
            'name' => $user->name ?: $user->username,
            'amount' => Money::fromMinor((int) $payment->amount_minor, (string) $payment->currency),
            // The views fall back to the soum label without this, so a dollar charge would
            // read "11.99 so'm" in the mail while the attached PDF reads "11.99 USD".
            'currency' => (string) $payment->currency,
            'currencyLabel' => Money::currencyLabel((string) $payment->currency, $locale),
            'paymentId' => $payment->displayReference(),
            'planName' => $planName,
            'duration' => $duration,
            'endDate' => (string) data_get($receipt->data, 'end_date', ''),
            'paymentMethod' => (string) data_get($receipt->data, 'payment_method', $provider?->name ?: __('billing.unknown_provider', [], $locale)),
            'paidAt' => (string) data_get($receipt->data, 'paid_at', ''),
            'amountMeta' => (string) data_get($receipt->data, 'amount_meta', $planName.($duration !== '' ? ' / '.$duration : '')),
            'dashboardUrl' => $dashboardUrl,
            'supportUrl' => $supportUrl,
            'faqUrl' => Localization::appAbsoluteUrl(Localization::path('/pricing', $locale)),
            'refundUrl' => Localization::appAbsoluteUrl(route('legal.refund', ['locale' => $locale])),
            'privacyUrl' => Localization::appAbsoluteUrl(route('legal.privacy', ['locale' => $locale])),
            'telegramUrl' => trim((string) data_get(config('edugames.social_links'), 'telegram.href', '')),
            'supportEmail' => __('legal.contact_email', [], $locale),
            'ctaText' => $this->translated('billing.receipt.cta_dashboard', $locale, fallbackLiteral: 'Open dashboard'),
            'brandTagline' => $brandTagline,
            'headerCaption' => $brandTagline,
            'logoWidth' => 228,
            'receiptTitle' => $this->translated('billing.receipt.plan_activated', $locale, ['plan' => $planName], $planName.' activated'),
            'receiptSubtitle' => $this->translated('billing.receipt.document_label', $locale, fallbackLiteral: 'Payment receipt'),
            'heroBadge' => $this->translated('billing.receipt.hero_badge', $locale, fallbackLiteral: 'Verified payment'),
            'heroCopy' => $this->translated('billing.receipt.hero_copy', $locale, fallbackLiteral: 'Payment confirmed successfully.'),
            'trustRow' => $this->translated('billing.receipt.trust_row', $locale, fallbackLiteral: '256-bit SSL | Verified payment | Secure checkout'),
            'headerStyle' => 'light',
            'isTestMode' => (bool) data_get($receipt->data, 'is_test_mode', false),
            'sandboxBadge' => $this->translated('billing.receipt.sandbox_badge', $locale, fallbackLiteral: 'Sandbox test'),
            'sandboxNotice' => $this->translated('billing.receipt.sandbox_notice', $locale, fallbackLiteral: 'This receipt belongs to a sandbox payment flow.'),
            'securityTitle' => $this->translated('billing.receipt.security_title', $locale, fallbackLiteral: 'Security notice'),
            'securityCopy' => $this->translated('billing.receipt.security_copy', $locale, fallbackLiteral: 'This payment is securely protected.'),
            'securityWarning' => $this->translated('billing.receipt.security_warning', $locale, fallbackLiteral: 'We never ask for SMS codes or passwords.'),
            'securityAction' => $this->translated('billing.receipt.security_action', $locale, fallbackLiteral: 'If this was not you, contact support immediately.'),
            'supportEmailLabel' => $this->translated('billing.receipt.support_email', $locale, fallbackLiteral: 'Support email'),
            'telegramLabel' => $this->translated('billing.receipt.telegram', $locale, fallbackLiteral: 'Telegram'),
            'faqLabel' => $this->translated('billing.receipt.faq', $locale, fallbackLiteral: 'FAQ'),
            'refundLabel' => $this->translated('billing.receipt.refund_policy', $locale, fallbackLiteral: 'Refund policy'),
            'privacyLabel' => $this->translated('billing.receipt.privacy_policy', $locale, fallbackLiteral: 'Privacy policy'),
        ];

        if ($schoolMessage !== null) {
            $data = array_merge($data, [
                'preheader' => $schoolMessage,
                'heroCopy' => __('billing.receipt.email_title', [], $locale),
                'emailSubtitle' => $schoolMessage,
                'emailConfirmation' => $schoolMessage === $schoolReceived ? '' : $schoolMessage,
                'note' => $schoolReceived,
                ...$this->schoolLink($billedSchool, $locale, $supportUrl, $heldNotice !== null),
            ]);
        }

        if ($this->sendViaSmtp($payment, $user, $path, $data)) {
            return true;
        }

        return $this->sendViaBrevoApi($payment, $user, $path, $data);
    }

    /**
     * @return array{ctaText: string, dashboardUrl: string}
     */
    private function schoolLink(?Organization $school, string $locale, string $supportUrl, bool $held): array
    {
        if ($held) {
            return ['ctaText' => __('billing.result.cta_support', [], $locale), 'dashboardUrl' => $supportUrl];
        }

        if ($school === null) {
            return [
                'ctaText' => __('billing.result.cta_history', [], $locale),
                'dashboardUrl' => Localization::appAbsoluteUrl(Localization::path('/payments', $locale)),
            ];
        }

        return [
            'ctaText' => __('organization.checkout.open_billing', [], $locale),
            'dashboardUrl' => Localization::appAbsoluteUrl(Localization::path('/dashboard/organization/billing', $locale)).'?organization='.$school->uuid,
        ];
    }

    private function schoolToOpen(Payment $payment, User $user): ?Organization
    {
        $school = $payment->organizationSubscription?->organization;

        return $school instanceof Organization
            && OrganizationSupport::isEnabled()
            && OrganizationMember::query()->forConsole($user->getKey())->where('organization_id', $school->getKey())->exists()
            && Gate::forUser($user)->allows('manageBilling', $school)
                ? $school
                : null;
    }

    private function sendViaSmtp(Payment $payment, User $user, string $path, array $data): bool
    {
        try {
            Mail::send(['html' => 'emails.billing.receipt', 'text' => 'emails.billing.receipt-text'], $data, function ($message) use ($payment, $user, $data, $path): void {
                $message->to((string) $user->email, (string) ($user->name ?: $user->username))
                    ->subject((string) ($data['subject'] ?? __('billing.receipt.email_subject')))
                    ->attach($path, [
                        'as' => $payment->receiptFilename(),
                        'mime' => 'application/pdf',
                    ]);
            });
        } catch (Throwable $e) {
            Log::warning('payment receipt mail send failed', [
                'payment_id' => $payment->getKey(),
                'user_id' => $user->getKey(),
                ...SafeExternalFailure::context($e),
            ]);

            return false;
        }

        return true;
    }

    private function sendViaBrevoApi(Payment $payment, User $user, string $path, array $data): bool
    {
        $apiKey = trim((string) config('edugames.brevo.api_key', ''));
        $apiUrl = trim((string) config('edugames.brevo.api_url', ''));
        $fromEmail = trim((string) config('edugames.brevo.smtp.from_address', ''));
        $fromName = trim((string) config('edugames.brevo.smtp.from_name', config('app.name', 'EduGames.uz')));

        if ($apiKey === '' || $apiUrl === '' || $fromEmail === '') {
            return false;
        }

        $binary = @file_get_contents($path);

        if (! is_string($binary) || $binary === '') {
            return false;
        }

        try {
            $response = Http::timeout(20)
                ->withOptions(['verify' => $this->shouldVerifyHttpTls()])
                ->acceptJson()
                ->withHeaders([
                    'api-key' => $apiKey,
                    'content-type' => 'application/json',
                ])
                ->post($apiUrl, [
                    'sender' => [
                        'name' => $fromName !== '' ? $fromName : config('app.name', 'EduGames.uz'),
                        'email' => $fromEmail,
                    ],
                    'to' => [[
                        'email' => (string) $user->email,
                        'name' => (string) ($user->name ?: $user->username),
                    ]],
                    'subject' => (string) ($data['subject'] ?? __('billing.receipt.email_subject')),
                    'htmlContent' => View::make('emails.billing.receipt', $data)->render(),
                    'textContent' => trim(View::make('emails.billing.receipt-text', $data)->render()),
                    'attachment' => [[
                        'name' => $payment->receiptFilename(),
                        'content' => base64_encode($binary),
                    ]],
                ]);
        } catch (Throwable $e) {
            Log::warning('payment receipt brevo fallback failed', [
                'payment_id' => $payment->getKey(),
                'user_id' => $user->getKey(),
                ...SafeExternalFailure::context($e),
            ]);

            return false;
        }

        if ($response->successful()) {
            return true;
        }

        Log::warning('payment receipt brevo fallback rejected', [
            'payment_id' => $payment->getKey(),
            'user_id' => $user->getKey(),
            'status' => $response->status(),
            'error_code' => $response->json('code'),
        ]);

        return false;
    }

    private function shouldVerifyHttpTls(): bool
    {
        return (bool) config('edugames.mail.http_verify', true);
    }

    private function translated(string $key, string $locale, array $replace = [], ?string $fallbackLiteral = null): string
    {
        $value = __($key, $replace, $locale);

        if ($value !== $key) {
            return $value;
        }

        $fallback = __($key, $replace, 'en');

        if ($fallback !== $key) {
            return $fallback;
        }

        return $fallbackLiteral ?? $key;
    }
}
