<?php

use App\Models\OrganizationLead;
use App\Services\Organizations\OrganizationLeadService;
use App\Support\LegalDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('organizations.enabled', true);
});

function leadConsentPayload(array $overrides = []): array
{
    return array_merge([
        'organization_name' => 'Consent School',
        'organization_type' => 'school',
        'contact_name' => 'Direktor Ismi',
        'contact_job_title' => 'Direktor',
        'contact_email' => 'consent-lead@example.test',
        'contact_phone' => '+998901234567',
        'teacher_count' => 25,
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'consent' => '1',
    ], $overrides);
}

it('records which document the lead accepted, at which version and when', function (): void {
    $this->post('/uz/organizations/enquiry', leadConsentPayload())
        ->assertRedirect()
        ->assertSessionHas('organization_lead_sent', true);

    $lead = OrganizationLead::query()->firstOrFail();

    expect($lead->consent_document)->toBe('privacy')
        ->and($lead->consent_version)->toBe(LegalDocuments::version('privacy'))
        ->and($lead->consent_accepted_at)->not->toBeNull();
});

it('leaves the consent columns null when no acceptance was submitted', function (): void {
    $attributes = leadConsentPayload();
    unset($attributes['consent']);

    $lead = app(OrganizationLeadService::class)->capture($attributes, '203.0.113.9');

    expect($lead->consent_document)->toBeNull()
        ->and($lead->consent_version)->toBeNull()
        ->and($lead->consent_accepted_at)->toBeNull();
});

it('claims no version when none is configured for the accepted document', function (): void {
    config()->set('legal.versions.privacy', '');

    $lead = app(OrganizationLeadService::class)->capture(leadConsentPayload(), '203.0.113.9');

    expect($lead->consent_document)->toBeNull()
        ->and($lead->consent_version)->toBeNull()
        ->and($lead->consent_accepted_at)->toBeNull();
});

it('still refuses a submission whose consent box is not ticked', function (): void {
    $payload = leadConsentPayload();
    unset($payload['consent']);

    $this->post('/uz/organizations/enquiry', $payload)
        ->assertSessionHasErrors('consent');

    expect(OrganizationLead::query()->count())->toBe(0);
});
