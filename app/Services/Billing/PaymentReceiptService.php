<?php

namespace App\Services\Billing;

use App\Models\OrganizationLicenceEntry;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\User;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Support\Billing\SchoolPurchase;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class PaymentReceiptService
{
    /**
     * The rails the published offer names EduGames.uz as the seller of (the offer text
     * under `lang`, section 6). The set is closed on this side rather than on the provider
     * side: a rail nobody listed here prints no seller claim at all, instead of claiming a
     * sale the platform may not have made.
     */
    private const PLATFORM_SOLD_PROVIDERS = ['click', 'click_card', 'paynet', 'bank_transfer'];

    /**
     * The rails on which the buyer hands over card details, and the only ones whose document
     * carries the card warnings. A wallet, a bank transfer or an administrator's grant has no
     * card, no CVV and no SMS code, so warning about them there teaches the reader to expect
     * a message this platform would never send.
     */
    private const CARD_PROVIDERS = ['click', 'click_card', 'lemon_squeezy'];

    public function generate(Payment $payment, ?string $locale = null): PaymentReceipt
    {
        if ($payment->isEnteredByHand()) {
            throw new RuntimeException('payment_receipt_entered_by_hand');
        }

        $payment->loadMissing(['user.activeSubscription', 'plan', 'provider', 'intent', 'subscription', 'organizationSubscription', 'licenceEntries']);
        $user = $payment->user;
        $locale = $locale ?: ($user?->locale ?: app()->getLocale());

        $existing = PaymentReceipt::query()
            ->where('payment_id', $payment->getKey())
            ->where('locale', $locale)
            ->first();

        if ($existing && Storage::disk($existing->disk)->exists($existing->path)) {
            return $existing;
        }

        $data = $this->data($payment, $locale);
        $snapshot = [
            'user_id' => $payment->user_id,
            'data' => $data['receipt'],
            'generated_at' => now(),
        ];

        // The row is written first: a file without a row is unreachable, while a row
        // without a file is healed on the next download.
        $receipt = $existing ?? $this->claim($payment, $locale, $snapshot);

        if (! $receipt->wasRecentlyCreated) {
            if (Storage::disk($receipt->disk)->exists($receipt->path)) {
                return $receipt;
            }

            $receipt->update($snapshot);
        }

        $pdf = Pdf::loadView('pdf.payment-receipt', $data)
            ->setPaper('a4')
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');

        $disk = Storage::disk($receipt->disk);

        if (! $disk->put($receipt->path, $pdf->output())) {
            $disk->delete($receipt->path);

            throw new RuntimeException('payment_receipt_write_failed');
        }

        return $receipt;
    }

    /**
     * The row stays and its file is rendered anew on the next download, so a receipt read
     * while the licence was held does not go on saying so.
     */
    public function discardRendered(Payment $payment): void
    {
        PaymentReceipt::query()
            ->where('payment_id', $payment->getKey())
            ->get()
            ->each(function (PaymentReceipt $receipt): void {
                Storage::disk($receipt->disk)->delete($receipt->path);
            });
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function claim(Payment $payment, string $locale, array $snapshot): PaymentReceipt
    {
        $uuid = (string) Str::uuid();

        return PaymentReceipt::query()->createOrFirst(
            [
                'payment_id' => $payment->getKey(),
                'locale' => $locale,
            ],
            [
                'uuid' => $uuid,
                'disk' => 'local',
                'path' => "payment-receipts/{$uuid}.pdf",
                ...$snapshot,
            ],
        );
    }

    /**
     * `receipt` is the snapshot persisted on the row and read back by the receipt e-mail;
     * everything beside it is render state, so the parties, the document kind and the
     * security copy are resolved per render and never copied into storage.
     */
    public function data(Payment $payment, string $locale): array
    {
        $payment->loadMissing(['user.activeSubscription', 'plan', 'provider', 'intent', 'subscription', 'organizationSubscription', 'licenceEntries']);
        $user = $payment->user;
        $plan = $payment->plan;
        $intentMetadata = (array) data_get($payment, 'intent.metadata', []);

        // A licence payment is dated by the licence alone: the owner's personal plan is not
        // what the money bought, so it is no fallback on that branch.
        $periodStartsAt = $this->period($payment, $user, 'current_period_starts_at');
        $endDate = $this->period($payment, $user, 'current_period_ends_at');
        $paidAt = $payment->paid_at ?: $payment->created_at;

        // Nothing was sold for nothing: a zero total is an activation, whatever rail carried
        // it, so the document says what happened rather than calling itself a payment.
        $isActivation = (int) $payment->amount_minor === 0;
        $isTestMode = $this->isTestMode($payment);
        $planName = $plan?->name ?: __('billing.unknown_plan', [], $locale);
        $duration = $this->duration($plan, $intentMetadata, $periodStartsAt, $endDate, $locale);
        $amount = Money::fromMinor((int) $payment->amount_minor, (string) $payment->currency);
        $currencyLabel = $this->currencyLabel($payment, $locale);

        $withheld = data_get($intentMetadata, CheckoutService::ACTIVATION_WITHHELD) === true;
        $withheldNotice = $this->translated('billing.receipt.activation_withheld', $locale, fallbackLiteral: 'Payment received, but this payment did not activate a plan. Please contact support.');
        $security = $this->security($payment, $locale, $isActivation);
        $heldNotice = $this->licenceHeldNotice($payment, $locale);

        if ($heldNotice !== null) {
            $withheld = true;
            $withheldNotice = $heldNotice;
        }

        if ($withheld) {
            $periodStartsAt = null;
            $endDate = null;
            $duration = '';
            $security['points'][0] = $withheldNotice;
        }

        return [
            'locale' => $locale,
            'isActivation' => $isActivation,
            'brandTagline' => $this->translated('billing.receipt.brand_tagline', $locale, fallbackLiteral: 'Educational games and lesson materials — on one platform'),
            'isTestMode' => $isTestMode,
            'documentTitle' => $isActivation
                ? $this->translated('billing.receipt.activation_label', $locale, fallbackLiteral: 'Plan activation confirmation')
                : $this->translated('billing.receipt.document_label', $locale, fallbackLiteral: 'Payment receipt'),
            'documentStatus' => $isActivation
                ? $this->translated('billing.receipt.activation_status', $locale, fallbackLiteral: 'Activated')
                : (string) __('billing.statuses.paid', [], $locale),
            'documentSubtitle' => match (true) {
                $withheld => $withheldNotice,
                $payment->organization_subscription_id !== null => SchoolPurchase::fromPayment($payment)->message($locale),
                default => $this->translated('billing.receipt.plan_activated', $locale, ['plan' => $planName], $planName.' activated'),
            },
            'sandboxBadge' => $this->translated('billing.receipt.sandbox_badge', $locale, fallbackLiteral: 'Sandbox test'),
            'seller' => $this->seller($payment, $locale, $isActivation),
            'buyer' => $this->buyer($user, $locale, $isActivation),
            'documentRole' => $isActivation ? null : $this->documentRole($payment, $locale),
            'providerReference' => $this->providerReference($payment),
            'currencyLabel' => $currencyLabel,
            'priceLine' => $amount.' '.$currencyLabel,
            'periodStarts' => $periodStartsAt?->format('d.m.Y') ?: '',
            'security' => $security,
            'footerNote' => $this->cardRail($payment)
                ? $this->translated('billing.receipt.security_copy', $locale, fallbackLiteral: 'This payment is securely protected.')
                : null,
            'receipt' => [
                'amount' => $amount,
                'payment_id' => $payment->displayReference(),
                'plan' => $planName,
                'duration' => $duration,
                'end_date' => $endDate?->format('d.m.Y') ?: '',
                'payment_method' => $this->providerLabel($payment, $locale),
                'paid_at' => $paidAt?->timezone(config('app.timezone'))->format('d.m.Y H:i') ?: '',
                'status' => __('billing.statuses.'.strtolower($payment->status->value), [], $locale),
                'amount_meta' => $duration === ''
                    ? $planName
                    : $this->translated('billing.receipt.amount_meta', $locale, ['plan' => $planName, 'duration' => $duration], $planName.' / '.$duration),
                'is_test_mode' => $isTestMode,
            ],
        ];
    }

    /**
     * The term is read off the period the payment actually opened, and is stated only when
     * something states it. `plans.duration_months` is `0` on the plans an administrator grants
     * in days, so flooring it to one month printed a term no row supports beside dates that
     * contradict it.
     *
     * @param  array<string, mixed>  $intentMetadata
     */
    private function duration(mixed $plan, array $intentMetadata, mixed $startsAt, mixed $endsAt, string $locale): string
    {
        $months = (int) ($plan?->duration_months ?: data_get($intentMetadata, 'duration_months', 0));

        if ($months > 0) {
            return (string) trans_choice('billing.receipt.months', $months, ['count' => $months], $locale);
        }

        if ($startsAt === null || $endsAt === null) {
            return '';
        }

        $days = (int) $startsAt->diffInDays($endsAt, true);

        return $days < 1 ? '' : (string) trans_choice('billing.receipt.days', $days, ['count' => $days], $locale);
    }

    public function licenceHeldNotice(Payment $payment, string $locale): ?string
    {
        return $payment->organization_subscription_id !== null && $this->licenceDeferred($payment)
            ? $this->translated('billing.receipt.licence_deferred', $locale, fallbackLiteral: 'Payment received, but it has not been applied to the school licence yet. Please contact support.')
            : null;
    }

    private function licenceDeferred(Payment $payment): bool
    {
        return $payment->licenceEntries->contains('status', OrganizationLicenceEntry::STATUS_DEFERRED)
            || ($payment->licenceEntries->isNotEmpty() && $payment->licenceEntries->every(fn (OrganizationLicenceEntry $entry): bool => $entry->applied_at === null))
            || ($payment->intent !== null && app(CheckoutService::class)->licenceActivationDeferred($payment->intent));
    }

    /**
     * A licence payment is dated by the rows it wrote, so a later year never moves the
     * dates on an earlier receipt; a payment older than the rows reads the licence.
     */
    private function period(Payment $payment, ?User $user, string $column): mixed
    {
        if ($payment->organization_subscription_id !== null) {
            $given = $payment->licenceEntries->whereNotNull('applied_at');

            return $given->isEmpty()
                ? data_get($payment, 'organizationSubscription.'.$column)
                : ($column === 'current_period_starts_at' ? $given->min('starts_at') : $given->max('ends_at'));
        }

        return data_get($payment, 'subscription.'.$column)
            ?? data_get($user, 'activeSubscription.'.$column);
    }

    /**
     * @return array{title: string, name: string, lines: list<string>}
     */
    private function seller(Payment $payment, string $locale, bool $isActivation): array
    {
        if (! $isActivation && $this->isProviderManaged($payment)) {
            return [
                'title' => $this->translated('billing.receipt.seller_of_record', $locale, fallbackLiteral: 'Seller of record'),
                'name' => $this->providerLabel($payment, $locale),
                'lines' => [$this->translated('billing.receipt.seller_provider_line', $locale, fallbackLiteral: 'The invoice it issues for this payment carries its full particulars.')],
            ];
        }

        // All or nothing, as on the organization documents, and read through their one reader:
        // a seller named without its TIN and address is not printed at all.
        $requisites = OrganizationInvoiceService::sellerRequisites();

        $lines = [];

        if ($requisites !== null) {
            $lines[] = __('organization.documents.tin', [], $locale).': '.$requisites['tin'];
            $lines[] = $requisites['legal_address'];
        }

        $lines[] = (string) __('legal.contact_email', [], $locale);

        return [
            'title' => (! $isActivation && in_array($this->providerCode($payment), self::PLATFORM_SOLD_PROVIDERS, true))
                ? $this->translated('billing.receipt.seller', $locale, fallbackLiteral: 'Seller')
                : $this->translated('billing.receipt.issued_by', $locale, fallbackLiteral: 'Service provider'),
            'name' => (string) ($requisites['legal_name'] ?? config('app.name', 'EduGames.uz')),
            'lines' => array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== '')),
        ];
    }

    /**
     * @return array{title: string, name: string, lines: list<string>}|null
     */
    private function buyer(?User $user, string $locale, bool $isActivation): ?array
    {
        if (! $user instanceof User) {
            return null;
        }

        $name = trim((string) ($user->name ?: $user->username));
        $email = trim((string) $user->email);

        if ($name === '' && $email === '') {
            return null;
        }

        return [
            'title' => $isActivation
                ? $this->translated('billing.receipt.account_holder', $locale, fallbackLiteral: 'Account')
                : $this->translated('billing.receipt.billed_to', $locale, fallbackLiteral: 'Billed to'),
            'name' => $name !== '' ? $name : $email,
            'lines' => ($name !== '' && $email !== '') ? [$email] : [],
        ];
    }

    /**
     * @return array{title: string, points: list<string>, alert: string}
     */
    private function security(Payment $payment, string $locale, bool $isActivation): array
    {
        $points = [$payment->organization_subscription_id === null
            ? $this->translated('billing.receipt.note', $locale, fallbackLiteral: 'The features included in your plan are now active.')
            : SchoolPurchase::received()->message($locale)];

        if ($this->cardRail($payment)) {
            $points[] = $this->translated('billing.receipt.security_warning', $locale, fallbackLiteral: 'We never ask for SMS codes or passwords.');
        }

        return [
            'title' => $this->translated('billing.receipt.security_title', $locale, fallbackLiteral: 'Security notice'),
            'points' => $points,
            'alert' => $isActivation
                ? $this->translated('billing.receipt.activation_security_action', $locale, fallbackLiteral: 'If you do not recognise this activation, contact support.')
                : $this->translated('billing.receipt.security_action', $locale, fallbackLiteral: 'If this was not you, contact support immediately.'),
        ];
    }

    private function documentRole(Payment $payment, string $locale): ?string
    {
        if (! $this->isProviderManaged($payment)) {
            return null;
        }

        return $this->translated(
            'billing.receipt.document_role_provider',
            $locale,
            ['provider' => $this->providerLabel($payment, $locale)],
            'This receipt covers the plan and the access it grants. The charge itself was taken by the payment provider, which issues its own invoice for it.',
        );
    }

    private function providerReference(Payment $payment): ?string
    {
        $reference = trim(OrganizationInvoiceService::typedReference($payment));

        // A bank-transfer reference is admin-typed and up to 120 characters, wider than the
        // value column the receipt prints it in.
        return $reference === '' ? null : Str::limit($reference, 44);
    }

    /**
     * The provider's display name has one source for the whole application, and it is
     * translated: `payment_providers.name` holds an English administrative label, which is
     * what put "Admin grant" on an Uzbek document.
     */
    private function providerLabel(Payment $payment, string $locale): string
    {
        $code = $this->providerCode($payment);
        $key = 'billing.providers.'.$code.'.title';
        $title = __($key, [], $locale);

        if (is_string($title) && $title !== $key && trim($title) !== '') {
            return $title;
        }

        return (string) (data_get($payment, 'provider.name') ?: __('billing.unknown_provider', [], $locale));
    }

    /**
     * The receipt states the unit the payment row carries rather than the one the reader's
     * locale prefers, so an amount taken in another currency can never print under the local
     * currency label.
     */
    private function currencyLabel(Payment $payment, string $locale): string
    {
        return Money::currencyLabel((string) $payment->currency, $locale);
    }

    private function cardRail(Payment $payment): bool
    {
        return in_array($this->providerCode($payment), self::CARD_PROVIDERS, true);
    }

    private function isProviderManaged(Payment $payment): bool
    {
        return $this->providerCode($payment) === LemonSqueezyWebhookService::PROVIDER_CODE;
    }

    private function providerCode(Payment $payment): string
    {
        return Str::lower(trim((string) data_get($payment, 'provider.code', '')));
    }

    private function isTestMode(Payment $payment): bool
    {
        $providerCode = $this->providerCode($payment);
        $intentMetadata = (array) data_get($payment, 'intent.metadata', []);
        $note = Str::lower(trim((string) $payment->note));

        return (bool) data_get($intentMetadata, 'manual_seed', false)
            || str_contains($providerCode, 'test')
            || str_contains($providerCode, 'sandbox')
            || str_contains($note, 'manual');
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
