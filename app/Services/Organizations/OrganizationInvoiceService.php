<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationInvoiceStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Models\AppSetting;
use App\Models\Organization;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\User;
use App\Support\Localization;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OrganizationInvoiceService
{
    public const DOCUMENTS = ['contract', 'invoice', 'act'];

    public const PROVIDER_CODE = 'bank_transfer';

    public const OVERDUE_ACTION = 'invoice.overdue';

    private const PAYMENT_NOTE_PREFIX = 'organization-invoice:';

    public function __construct(
        private readonly OrganizationLicenceService $licences,
        private readonly OrganizationAuditService $audit,
        private readonly OrganizationNotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $quote
     */
    public function issue(
        Organization $organization,
        OrganizationSubscription $licence,
        array $quote,
        string $kind = OrganizationInvoice::KIND_NEW,
    ): OrganizationInvoice {
        $dueDays = max(1, (int) config('organizations.invoice_due_days', 10));

        $invoice = DB::transaction(function () use ($organization, $licence, $quote, $kind, $dueDays): OrganizationInvoice {
            $number = $this->allocateNumber();

            return OrganizationInvoice::query()->create([
                'uuid' => (string) Str::uuid(),
                'number' => $number,
                'organization_id' => $organization->getKey(),
                'organization_subscription_id' => $licence->getKey(),
                'status' => OrganizationInvoiceStatus::Issued->value,
                'kind' => $kind,
                'seats' => (int) $quote['seats'],
                'unit_price_minor' => (int) $quote['unit_price_minor'],
                'subtotal_minor' => (int) $quote['net_minor'],
                'vat_rate_bp' => (int) $quote['vat_rate_bp'],
                'vat_minor' => (int) $quote['vat_minor'],
                'total_minor' => (int) $quote['total_gross_minor'],
                'currency' => (string) $quote['currency'],
                'contract_number' => $number,
                'issued_at' => now(),
                'due_at' => now()->addDays($dueDays),
            ]);
        });

        $this->audit->record($organization, 'invoice.issued', null, null, [
            'invoice_id' => (int) $invoice->getKey(),
            'seats' => (int) $invoice->seats,
        ]);

        Log::info('organization.invoice.issued', [
            'organization_id' => (int) $organization->getKey(),
            'invoice_id' => (int) $invoice->getKey(),
        ]);

        foreach ($this->notifications->managers($organization) as $admin) {
            $this->notifications->invoiceIssued($admin, $organization, $invoice->number);
        }

        return $invoice;
    }

    /**
     * Idempotent by contract: a replayed confirmation activates one licence and
     * writes one Payment row, enforced by re-reading the status under a row lock.
     */
    public function markPaid(
        OrganizationInvoice $invoice,
        User $admin,
        string $paymentReference,
        ?SeatConflictException &$deferral = null,
    ): OrganizationInvoice {
        $deferral = null;

        return DB::transaction(function () use ($invoice, $admin, $paymentReference, &$deferral): OrganizationInvoice {
            $locked = OrganizationInvoice::query()
                ->whereKey($invoice->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            Gate::forUser($admin)->authorize('markPaid', $locked);

            if (OrganizationInvoiceStatus::normalize($locked->status) === OrganizationInvoiceStatus::Paid) {
                return $locked;
            }

            $locked->forceFill([
                'status' => OrganizationInvoiceStatus::Paid->value,
                'paid_at' => now(),
                'paid_confirmed_by_admin_id' => $admin->getKey(),
                'payment_reference' => mb_substr(trim($paymentReference), 0, 120),
            ])->save();

            $licence = $locked->organization_subscription_id === null
                ? null
                : OrganizationSubscription::query()->whereKey($locked->organization_subscription_id)->first();

            if ($licence instanceof OrganizationSubscription) {
                $this->recordPayment($locked, $licence);

                $quote = [
                    'seats' => (int) $locked->seats,
                    'unit_price_minor' => (int) $locked->unit_price_minor,
                    'total_gross_minor' => (int) $locked->total_minor,
                    // `deferReduction()` issues a renewal below the paid seats only at the recorded seats_next.
                    OrganizationLicenceService::QUOTED_SEATS_NEXT => $locked->kind === OrganizationInvoice::KIND_RENEWAL
                        ? (int) $locked->seats
                        : null,
                ];

                try {
                    $locked->kind === OrganizationInvoice::KIND_RENEWAL
                        ? $this->licences->renew($licence, $quote)
                        : $this->licences->activate($licence, $quote);
                } catch (SeatConflictException $exception) {
                    $deferral = $exception;

                    // The bank transfer has already been received. Rolling the
                    // confirmation back would discard the paid status, the Payment row
                    // and the audit entry, and every retry would fail identically, so
                    // the licence is left for reconciliation instead — the same
                    // contract CheckoutService applies to a captured card payment.
                    Log::error('organization.invoice.licence_activation_deferred', [
                        'organization_id' => (int) $locked->organization_id,
                        'invoice_id' => (int) $locked->getKey(),
                        'licence_id' => (int) $licence->getKey(),
                        'reason' => $exception->reason,
                    ]);

                    $this->audit->record($locked->organization_id, 'invoice.licence_activation_deferred', (int) $admin->getKey(), null, [
                        'invoice_id' => (int) $locked->getKey(),
                        'licence_id' => (int) $licence->getKey(),
                        'reason' => $exception->reason,
                    ]);
                }
            }

            $this->audit->record($locked->organization_id, 'invoice.paid', (int) $admin->getKey(), null, [
                'invoice_id' => (int) $locked->getKey(),
            ]);

            Log::info('organization.invoice.paid', [
                'organization_id' => (int) $locked->organization_id,
                'invoice_id' => (int) $locked->getKey(),
            ]);

            $organization = Organization::query()->find($locked->organization_id);

            if ($organization instanceof Organization) {
                foreach ($this->notifications->managers($organization) as $admin) {
                    $this->notifications->invoicePaid($admin, $organization, $locked->number);
                }
            }

            return $locked->refresh();
        });
    }

    /**
     * Rendered into the private `local` disk, following PaymentReceiptService; the
     * stream is policy-gated and never publicly addressable.
     */
    public function documentPath(OrganizationInvoice $invoice, string $document, ?string $locale = null): string
    {
        abort_unless(\in_array($document, self::DOCUMENTS, true), 404);

        $locale = $locale ?: app()->getLocale();
        $version = $this->documentVersion($invoice);
        $path = "organization-invoices/{$invoice->uuid}-{$document}-{$locale}-{$version}.pdf";

        if (Storage::disk('local')->exists($path)) {
            return $path;
        }

        $pdf = Pdf::loadView('pdf.organization-'.$document, $this->data($invoice, $locale))
            ->setPaper('a4')
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');

        Storage::disk('local')->put($path, $pdf->output());
        $this->purgeStaleDocuments($invoice, $document, $locale, $path);

        return $path;
    }

    /**
     * The rendered PDF is cached under the state it was rendered from. An act fetched
     * before the transfer cleared must never be served again once the invoice is paid,
     * and `updated_at` alone cannot separate two changes inside the same second.
     */
    private function documentVersion(OrganizationInvoice $invoice): string
    {
        return substr(hash('sha256', implode('|', [
            // The seller block is configuration, not invoice state, so it has to enter
            // the key too: a PDF cached before the requisites were filled would
            // otherwise be served unchanged forever.
            json_encode(self::sellerRequisites()),
            (string) ($invoice->updated_at?->getTimestamp() ?: 0),
            OrganizationInvoiceStatus::normalize($invoice->status)->value,
            (string) ($invoice->paid_at?->getTimestamp() ?: 0),
            (string) $invoice->payment_reference,
            (string) $invoice->seats,
            (string) $this->licenceDurationMonths($invoice),
            (string) $invoice->total_minor,
        ])), 0, 12);
    }

    private function licenceDurationMonths(OrganizationInvoice $invoice): int
    {
        return max(1, (int) ($invoice->licence?->duration_months ?: 12));
    }

    private function purgeStaleDocuments(OrganizationInvoice $invoice, string $document, string $locale, string $keep): void
    {
        $prefix = "organization-invoices/{$invoice->uuid}-{$document}-{$locale}-";

        foreach (Storage::disk('local')->files('organization-invoices') as $file) {
            if ($file !== $keep && str_starts_with($file, $prefix)) {
                Storage::disk('local')->delete($file);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function data(OrganizationInvoice $invoice, string $locale): array
    {
        $invoice->loadMissing(['organization.billingProfile', 'licence.plan']);
        $organization = $invoice->organization;
        $profile = $organization?->billingProfile;

        return [
            'locale' => $locale,
            'logoPath' => public_path('images/logo/logo-w.svg'),
            'logoAvailable' => is_file(public_path('images/logo/logo-w.svg')),
            'supportUrl' => Localization::appAbsoluteUrl(Localization::path('/support', $locale)),
            'seller' => self::sellerRequisites(),
            'invoice' => [
                'number' => $invoice->number,
                'contract_number' => $invoice->contract_number ?: $invoice->number,
                'issued_at' => $invoice->issued_at?->format('d.m.Y') ?: '',
                'due_at' => $invoice->due_at?->format('d.m.Y') ?: '',
                'paid_at' => $invoice->paid_at?->format('d.m.Y') ?: '',
                'seats' => (int) $invoice->seats,
                'duration_months' => $this->licenceDurationMonths($invoice),
                'unit_price' => Money::fromMinor((int) $invoice->unit_price_minor),
                'subtotal' => Money::fromMinor((int) $invoice->subtotal_minor),
                'vat_rate' => number_format((int) $invoice->vat_rate_bp / 100, 0),
                'vat' => Money::fromMinor((int) $invoice->vat_minor),
                'total' => Money::fromMinor((int) $invoice->total_minor),
                'currency' => $invoice->currency,
                'kind' => $invoice->kind,
                'payment_reference' => $invoice->payment_reference,
            ],
            'organization' => [
                'name' => $organization?->name ?: '',
                'region' => $organization?->region_label ?: '',
                'district' => $organization?->district_label ?: '',
                'phone' => $organization?->contact_phone ?: '',
            ],
            'profile' => $profile === null ? null : [
                'legal_name' => $profile->legal_name,
                'tin' => $profile->tin,
                'oked' => $profile->oked,
                'vat_code' => $profile->vat_code,
                'bank_name' => $profile->bank_name,
                'bank_mfo' => $profile->bank_mfo,
                'bank_account' => $profile->bank_account,
                'legal_address' => $profile->legal_address,
                'director_name' => $profile->director_name,
                'contact_phone' => $profile->contact_phone,
                'contact_email' => $profile->contact_email,
            ],
        ];
    }

    /**
     * All or nothing. A document that names a seller without its TIN, address or bank
     * account is worse than one that names none: it looks like a payable requisite
     * block and is not one, so a partial configuration falls back to the app name.
     *
     * @return array<string, string>|null
     */
    public static function sellerRequisites(): ?array
    {
        $required = ['legal_name', 'tin', 'legal_address', 'bank_name', 'bank_mfo', 'bank_account', 'director_name'];
        $seller = [];

        foreach ($required as $key) {
            $value = trim((string) config('organizations.seller.'.$key, ''));

            if ($value === '') {
                return null;
            }

            $seller[$key] = $value;
        }

        return $seller;
    }

    /**
     * Never auto-cancel and never move the status: a bank transfer can clear after the
     * due date, and `organization_invoices.status` has no overdue state by design. The
     * invoice is surfaced to the admin queue instead, once per invoice.
     */
    public function markOverdueForReview(): int
    {
        $seen = 0;

        OrganizationInvoice::query()
            ->with('organization')
            ->where('status', OrganizationInvoiceStatus::Issued->value)
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->lazyById(100)
            ->each(function (OrganizationInvoice $invoice) use (&$seen): void {
                $seen++;
                $organization = $invoice->organization;

                if (! $organization instanceof Organization || $this->alreadyReportedOverdue($invoice)) {
                    return;
                }

                $this->audit->record($organization, self::OVERDUE_ACTION, null, null, [
                    'invoice_id' => (int) $invoice->getKey(),
                ]);

                Log::warning('organization.invoice.overdue', [
                    'organization_id' => (int) $organization->getKey(),
                    'invoice_id' => (int) $invoice->getKey(),
                ]);

                foreach ($this->notifications->managers($organization) as $admin) {
                    $this->notifications->invoiceOverdue($admin, $organization, $invoice->number);
                }
            });

        return $seen;
    }

    private function alreadyReportedOverdue(OrganizationInvoice $invoice): bool
    {
        return OrganizationAuditLog::query()
            ->where('organization_id', $invoice->organization_id)
            ->where('action', self::OVERDUE_ACTION)
            ->where('context->invoice_id', (int) $invoice->getKey())
            ->exists();
    }

    /**
     * Allocated from a locked counter row, never from count(): a deleted or
     * concurrently created invoice would otherwise reuse a number.
     */
    private function allocateNumber(): string
    {
        $year = now()->format('Y');
        $key = 'org_invoice_seq_'.$year;

        $setting = AppSetting::query()
            ->where('group', 'organizations')
            ->where('key', $key)
            ->lockForUpdate()
            ->first();

        if (! $setting instanceof AppSetting) {
            $setting = AppSetting::query()->create([
                'group' => 'organizations',
                'key' => $key,
                'type' => 'integer',
                'value' => 0,
            ]);

            $setting = AppSetting::query()
                ->whereKey($setting->getKey())
                ->lockForUpdate()
                ->firstOrFail();
        }

        $next = ((int) $setting->value) + 1;
        $setting->forceFill(['value' => $next])->save();

        $prefix = (string) config('organizations.invoice_number_prefix', 'EG');

        return sprintf('%s-%s-%06d', $prefix, $year, $next);
    }

    private function recordPayment(OrganizationInvoice $invoice, OrganizationSubscription $licence): void
    {
        $existing = Payment::query()
            ->where('organization_subscription_id', $licence->getKey())
            ->where('note', $this->paymentNote($invoice))
            ->first();

        if ($existing instanceof Payment) {
            return;
        }

        $organization = $invoice->organization ?: Organization::query()->find($invoice->organization_id);

        if (! $organization instanceof Organization) {
            return;
        }

        // `billing:open-rail` is the one writer that opens a rail; a lazily created row stays
        // closed like every other, since `is_active` alone renders a checkout card.
        $provider = PaymentProvider::query()->firstOrCreate(
            ['code' => self::PROVIDER_CODE],
            ['name' => 'Bank Transfer', 'is_active' => false],
        );

        Payment::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $organization->owner_user_id,
            'plan_id' => $licence->plan_id,
            'organization_subscription_id' => $licence->getKey(),
            'seats' => (int) $invoice->seats,
            'provider_id' => $provider->getKey(),
            'amount_minor' => (int) $invoice->total_minor,
            'currency' => (string) $invoice->currency,
            'status' => 'paid',
            // A bank transfer is real revenue, unlike the zero-amount admin grants
            // is_synthetic was introduced for.
            'is_synthetic' => false,
            'external_transaction_id' => mb_substr($invoice->number.'|'.$invoice->payment_reference, 0, 255),
            'note' => $this->paymentNote($invoice),
        ]);
    }

    private function paymentNote(OrganizationInvoice $invoice): string
    {
        return self::PAYMENT_NOTE_PREFIX.$invoice->number;
    }

    /**
     * The stored transaction id is unique per provider, so it opens with the invoice number;
     * a person reads the bank reference alone.
     */
    public static function typedReference(Payment $payment): string
    {
        $reference = (string) $payment->external_transaction_id;
        $note = (string) $payment->note;

        return str_starts_with($note, self::PAYMENT_NOTE_PREFIX)
            ? Str::chopStart($reference, substr($note, strlen(self::PAYMENT_NOTE_PREFIX)).'|')
            : $reference;
    }
}
