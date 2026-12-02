<?php

use App\Models\Country;
use App\Models\District;
use App\Models\Organization;
use App\Models\OrganizationLead;
use App\Models\Region;
use App\Models\User;
use App\Services\Organizations\OrganizationAddressResolver;
use App\Services\Organizations\OrganizationService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

function uzbekistan(): Country
{
    return Country::query()->firstOrCreate(['code' => 'UZ'], ['name' => 'Uzbekistan']);
}

function referenceRegion(): Region
{
    return Region::query()->create([
        'soato_id' => 1726000000,
        'name_uz' => 'Toshkent viloyati',
        'name_oz' => 'Тошкент вилояти',
        'name_ru' => 'Ташкентская область',
        'is_active' => true,
    ]);
}

// 23. Address rules.
it('stores both reference labels for an organization in a country with reference data', function (): void {
    $country = uzbekistan();
    $region = referenceRegion();
    $district = District::query()->create([
        'region_id' => $region->getKey(),
        'soato_id' => 1726260000,
        'name_uz' => 'Chirchiq',
        'name_oz' => 'Чирчиқ',
        'name_ru' => 'Чирчик',
        'is_active' => true,
    ]);

    $organization = app(OrganizationService::class)->create(User::factory()->create(), [
        'name' => 'Reference School',
        'type' => 'school',
        'contact_phone' => '+998901234567',
        'country_id' => $country->getKey(),
        'region_id' => $region->getKey(),
        'district_id' => $district->getKey(),
    ]);

    expect($organization->region_id)->toBe((int) $region->getKey())
        ->and($organization->district_id)->toBe((int) $district->getKey())
        ->and($organization->region_label)->toBe('Toshkent viloyati')
        ->and($organization->district_label)->toBe('Chirchiq');
});

it('rejects a district that belongs to a different region', function (): void {
    $country = uzbekistan();
    $region = referenceRegion();
    $otherRegion = Region::query()->create([
        'soato_id' => 1703000000,
        'name_uz' => 'Andijon',
        'name_oz' => 'Андижон',
        'name_ru' => 'Андижан',
        'is_active' => true,
    ]);
    $foreignDistrict = District::query()->create([
        'region_id' => $otherRegion->getKey(),
        'soato_id' => 1703200000,
        'name_uz' => 'Asaka',
        'name_oz' => 'Асака',
        'name_ru' => 'Асака',
        'is_active' => true,
    ]);

    app(OrganizationAddressResolver::class)->resolve([
        'country_id' => $country->getKey(),
        'region_id' => $region->getKey(),
        'district_id' => $foreignDistrict->getKey(),
    ]);
})->throws(ValidationException::class);

it('stores free-text labels with null ids for a country without reference data', function (): void {
    $germany = Country::query()->firstOrCreate(['code' => 'DE'], ['name' => 'Germany']);

    $organization = app(OrganizationService::class)->create(User::factory()->create(), [
        'name' => 'Berlin Schule',
        'type' => 'school',
        'contact_phone' => '+4930123456',
        'country_id' => $germany->getKey(),
        'region_label' => 'Berlin',
        'district_label' => 'Mitte',
    ]);

    expect($organization->region_id)->toBeNull()
        ->and($organization->district_id)->toBeNull()
        ->and($organization->region_label)->toBe('Berlin')
        ->and($organization->district_label)->toBe('Mitte');
});

it('clears stale reference ids when the country changes to one without reference data', function (): void {
    $country = uzbekistan();
    $region = referenceRegion();
    $district = District::query()->create([
        'region_id' => $region->getKey(),
        'soato_id' => 1726260001,
        'name_uz' => 'Yangiyo\'l',
        'name_oz' => 'Янгийўл',
        'name_ru' => 'Янгиюль',
        'is_active' => true,
    ]);
    $germany = Country::query()->firstOrCreate(['code' => 'DE'], ['name' => 'Germany']);

    $organization = app(OrganizationService::class)->create(User::factory()->create(), [
        'name' => 'Moving School',
        'type' => 'school',
        'contact_phone' => '+998901234567',
        'country_id' => $country->getKey(),
        'region_id' => $region->getKey(),
        'district_id' => $district->getKey(),
    ]);

    app(OrganizationService::class)->updateProfile($organization, [
        'name' => 'Moving School',
        'type' => 'school',
        'contact_phone' => '+998901234567',
        'country_id' => $germany->getKey(),
        'region_id' => $region->getKey(),
        'district_id' => $district->getKey(),
        'region_label' => 'Bayern',
        'district_label' => 'München',
    ]);

    $organization->refresh();

    expect($organization->region_id)->toBeNull()
        ->and($organization->district_id)->toBeNull()
        ->and($organization->region_label)->toBe('Bayern');
});

it('resolves a reference name per locale with a Latin Uzbek fallback', function (): void {
    $resolver = app(OrganizationAddressResolver::class);

    expect($resolver->referenceName('Toshkent', 'Тошкент', 'Ташкент', 'ru'))->toBe('Ташкент')
        ->and($resolver->referenceName('Toshkent', 'Тошкент', 'Ташкент', 'oz'))->toBe('Тошкент')
        ->and($resolver->referenceName('Toshkent', 'Тошкент', 'Ташкент', 'de'))->toBe('Toshkent')
        ->and($resolver->referenceName('Toshkent', 'Тошкент', null, 'ru'))->toBe('Toshkent');
});

// 24. Public lead intake.
it('stores a lead from the public form and answers with a confirmation', function (): void {
    $payload = [
        'organization_name' => 'Big School',
        'organization_type' => 'school',
        'contact_name' => 'Direktor Ismi',
        'contact_job_title' => 'Direktor',
        'contact_email' => 'director@example.test',
        'contact_phone' => '+998901234567',
        'teacher_count' => 150,
        'student_count' => 2000,
        'note' => 'Please call in the morning.',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'consent' => '1',
    ];

    $this->post('/uz/organizations/enquiry', $payload)
        ->assertRedirect()
        ->assertSessionHas('organization_lead_sent', true);

    $lead = OrganizationLead::query()->firstOrFail();

    expect($lead->organization_name)->toBe('Big School')
        ->and($lead->teacher_count)->toBe(150)
        ->and($lead->status)->toBe(OrganizationLead::STATUS_NEW)
        ->and($lead->region_label)->toBe('Toshkent');
});

it('answers a filled honeypot exactly like a success while storing nothing', function (): void {
    $this->post('/uz/organizations/enquiry', [
        'organization_name' => 'Bot School',
        'organization_type' => 'school',
        'contact_name' => 'Bot',
        'contact_job_title' => 'Bot',
        'contact_email' => 'bot@example.test',
        'contact_phone' => '+998901234567',
        'teacher_count' => 10,
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'consent' => '1',
        'website' => 'http://spam.example',
    ])
        // Identical to the success path on purpose: a validation error would tell a
        // bot the honeypot exists.
        ->assertRedirect()
        ->assertSessionHas('organization_lead_sent', true)
        ->assertSessionHasNoErrors();

    expect(OrganizationLead::query()->count())->toBe(0);
});

it('rate limits the public enquiry form', function (): void {
    $payload = [
        'organization_name' => 'Repeat School',
        'organization_type' => 'school',
        'contact_name' => 'Someone',
        'contact_job_title' => 'Director',
        'contact_email' => 'repeat@example.test',
        'contact_phone' => '+998901234567',
        'teacher_count' => 20,
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'consent' => '1',
    ];

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->post('/uz/organizations/enquiry', $payload)->assertRedirect();
    }

    $this->post('/uz/organizations/enquiry', $payload)->assertStatus(429);
});

it('purges leads that stayed new past the retention window', function (): void {
    $lead = OrganizationLead::query()->create([
        'uuid' => (string) Illuminate\Support\Str::uuid(),
        'organization_name' => 'Old Lead',
        'organization_type' => 'school',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_name' => 'Someone',
        'contact_job_title' => 'Director',
        'contact_email' => 'old@example.test',
        'contact_phone' => '+998901234567',
        'teacher_count' => 5,
        'status' => OrganizationLead::STATUS_NEW,
        'locale' => 'uz',
    ]);

    $lead->forceFill(['created_at' => now()->subMonths(13)])->saveQuietly();

    expect(app(App\Services\Organizations\OrganizationLeadService::class)->purgeStale())->toBe(1)
        ->and(OrganizationLead::query()->count())->toBe(0);
});

// G8 — the invariant monitor sees address drift the form can no longer create.
it('reports an organization whose district no longer belongs to its region', function (): void {
    $country = uzbekistan();
    $region = referenceRegion();
    $otherRegion = Region::query()->create([
        'soato_id' => 1706000000,
        'name_uz' => 'Buxoro',
        'name_oz' => 'Бухоро',
        'name_ru' => 'Бухара',
        'is_active' => true,
    ]);
    $ownDistrict = District::query()->create([
        'region_id' => $region->getKey(),
        'soato_id' => 1726260002,
        'name_uz' => 'Bo\'ka',
        'name_oz' => 'Бўка',
        'name_ru' => 'Бука',
        'is_active' => true,
    ]);
    $foreignDistrict = District::query()->create([
        'region_id' => $otherRegion->getKey(),
        'soato_id' => 1706200000,
        'name_uz' => 'G\'ijduvon',
        'name_oz' => 'Ғиждувон',
        'name_ru' => 'Гиждуван',
        'is_active' => true,
    ]);

    $organization = app(OrganizationService::class)->create(User::factory()->create(), [
        'name' => 'Drift School',
        'type' => 'school',
        'contact_phone' => '+998901234567',
        'country_id' => $country->getKey(),
        'region_id' => $region->getKey(),
        'district_id' => $ownDistrict->getKey(),
    ]);

    expect(app(App\Services\Billing\BillingInvariantMonitor::class)->violations())
        ->not->toHaveKey('organizations_with_foreign_district');

    // Drift the row behind the form's back, as a bad backfill or manual edit would.
    Organization::query()->whereKey($organization->getKey())->update(['district_id' => $foreignDistrict->getKey()]);

    expect(app(App\Services\Billing\BillingInvariantMonitor::class)->violations())
        ->toHaveKey('organizations_with_foreign_district');
});
