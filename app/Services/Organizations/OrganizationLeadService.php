<?php

namespace App\Services\Organizations;

use App\Jobs\SendOrganizationLeadAlertJob;
use App\Models\OrganizationLead;
use App\Support\LegalDocuments;
use App\Support\Localization;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OrganizationLeadService
{
    public function __construct(
        private readonly OrganizationAddressResolver $addresses,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function capture(array $attributes, ?string $ip = null): OrganizationLead
    {
        $address = $this->addresses->resolve($attributes, app()->getLocale());

        $lead = OrganizationLead::query()->create(array_merge($this->consentAttributes($attributes), [
            'uuid' => (string) Str::uuid(),
            'organization_name' => mb_substr(trim((string) $attributes['organization_name']), 0, 160),
            'organization_type' => $this->normalizeType($attributes['organization_type'] ?? null),
            'country_id' => $address['country_id'],
            'region_id' => $address['region_id'],
            'district_id' => $address['district_id'],
            'region_label' => $address['region_label'],
            'district_label' => $address['district_label'],
            'contact_name' => mb_substr(trim((string) $attributes['contact_name']), 0, 160),
            'contact_job_title' => mb_substr(trim((string) $attributes['contact_job_title']), 0, 120),
            'contact_email' => mb_substr(strtolower(trim((string) $attributes['contact_email'])), 0, 255),
            'contact_phone' => mb_substr(trim((string) $attributes['contact_phone']), 0, 32),
            'teacher_count' => max(1, (int) $attributes['teacher_count']),
            'student_count' => ($attributes['student_count'] ?? null) === null || $attributes['student_count'] === ''
                ? null
                : max(0, (int) $attributes['student_count']),
            'note' => $this->textOrNull($attributes['note'] ?? null),
            'status' => OrganizationLead::STATUS_NEW,
            'locale' => Localization::normalize(app()->getLocale()) ?: 'uz',
            'submitted_ip' => $ip,
        ]));

        // Identifier only: the lead row holds a named individual's phone, e-mail and
        // employer, none of which may reach a log line.
        Log::info('organization.lead.received', [
            'lead_id' => (int) $lead->getKey(),
            'teacher_count' => (int) $lead->teacher_count,
            'region_id' => $lead->region_id,
        ]);

        if (trim((string) config('edugames.contact.telegram_chat_id')) !== '') {
            SendOrganizationLeadAlertJob::dispatch((int) $lead->getKey())->afterCommit();
        }

        return $lead;
    }

    /**
     * Retention covers every lead that never became a school. A converted or won lead
     * is the origin record of a live, invoiced organization, so deleting it destroys a
     * commercially referenced link; `anonymizeStaleConverted()` strips its personal
     * data instead and keeps the row.
     */
    public function purgeStale(): int
    {
        return OrganizationLead::query()
            ->where('created_at', '<', $this->retentionCutoff())
            ->whereNull('converted_organization_id')
            ->where('status', '!=', OrganizationLead::STATUS_WON)
            ->delete();
    }

    /**
     * The retained half of the same window: the lead keeps its link to the school it
     * became and loses the named individual's phone, e-mail and employer contact. The
     * cleared e-mail is the marker, so the sweep never rewrites a row twice.
     */
    public function anonymizeStaleConverted(): int
    {
        return OrganizationLead::query()
            ->where('created_at', '<', $this->retentionCutoff())
            ->where(function ($query): void {
                $query->whereNotNull('converted_organization_id')
                    ->orWhere('status', OrganizationLead::STATUS_WON);
            })
            ->where('contact_email', '!=', '')
            ->update([
                'contact_name' => '',
                'contact_job_title' => '',
                'contact_email' => '',
                'contact_phone' => '',
                'note' => null,
                'submitted_ip' => null,
            ]);
    }

    private function retentionCutoff(): \Illuminate\Support\Carbon
    {
        $months = max(1, (int) config('organizations.lead_retention_months', 12));

        return now()->subMonthsNoOverflow($months);
    }

    /**
     * The raw IP exists only for the anti-abuse window on the unauthenticated form;
     * past it the lead keeps its contact fields and loses the network identifier,
     * matching how the rest of the platform stores IPs hashed.
     */
    public function scrubStaleIps(): int
    {
        $days = max(1, (int) config('organizations.lead_ip_retention_days', 30));

        return OrganizationLead::query()
            ->whereNotNull('submitted_ip')
            ->where('created_at', '<', now()->subDays($days))
            ->update(['submitted_ip' => null]);
    }

    /**
     * The lead checkbox names the privacy policy alone, so the record claims that document
     * and no other. An unticked box or an unconfigured version leaves all three columns null:
     * an absent value must never read as a recorded acceptance.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function consentAttributes(array $attributes): array
    {
        $accepted = filter_var($attributes['consent'] ?? null, FILTER_VALIDATE_BOOLEAN);
        $version = LegalDocuments::version('privacy');

        if (! $accepted || $version === '') {
            return [
                'consent_document' => null,
                'consent_version' => null,
                'consent_accepted_at' => null,
            ];
        }

        return [
            'consent_document' => 'privacy',
            'consent_version' => $version,
            'consent_accepted_at' => now(),
        ];
    }

    private function normalizeType(mixed $type): string
    {
        $type = strtolower(trim((string) $type));

        return \in_array($type, (array) config('organizations.types', []), true) ? $type : 'other';
    }

    private function textOrNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 2000);
    }
}
