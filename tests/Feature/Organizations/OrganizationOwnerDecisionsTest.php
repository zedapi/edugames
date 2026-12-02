<?php

use App\Models\OrganizationInvoice;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\SeatService;
use App\Support\LegalDocuments;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

function ownerDecisionsInvoice(int $organizationId, int $licenceId, string $status = 'issued'): OrganizationInvoice
{
    return OrganizationInvoice::query()->create([
        'uuid' => (string) Str::uuid(),
        'organization_id' => $organizationId,
        'organization_subscription_id' => $licenceId,
        'number' => 'INV-'.Str::upper(Str::random(6)),
        'status' => $status,
        'seats' => 3,
        'unit_price_minor' => 19_900_000,
        'subtotal_minor' => 53_303_571,
        'vat_minor' => 6_396_429,
        'vat_rate_bp' => 1200,
        'total_minor' => 59_700_000,
        'currency' => 'UZS',
        'issued_at' => now(),
        'due_at' => now()->addDays(5),
        'paid_at' => $status === 'paid' ? now() : null,
    ]);
}

// Item 1 (QA-01). The console must name the date a reduction takes effect: a bare
// "saved" reads as "applied now", and the live period keeps its paid seats.
it('names the effective date when a seat reduction is saved', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10, [
        'current_period_ends_at' => now()->addMonths(4)->startOfDay(),
    ]);

    $this->actingAs($organization->owner)
        ->from('/uz/dashboard/organization/billing')
        ->post('/uz/dashboard/organization/seats', ['seats_next' => 6])
        ->assertRedirect();

    $expected = __('organization.flash.seats_next_saved', [
        'seats' => 6,
        'date' => $licence->fresh()->current_period_ends_at->format('d.m.Y'),
    ]);

    expect(session('status'))->toBe($expected)
        ->and((int) $licence->fresh()->seats_next)->toBe(6)
        // The live period is untouched: the school keeps what it paid for.
        ->and((int) $licence->fresh()->seats_paid)->toBe(10);
});

it('applies the saved reduction to the period bought after the licence lapses', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 10, [
        'seats_next' => 6,
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ]);

    app(\App\Services\Organizations\OrganizationLicenceService::class)
        ->renew($licence->fresh(), ['seats' => 6]);

    expect((int) $licence->fresh()->seats_paid)->toBe(6)
        ->and($licence->fresh()->seats_next)->toBeNull();
});

// Item 2 (DB-01/DB-07). The blocking conditions are read before `migrate`, so the
// batch never aborts half-applied on a constraint the data cannot satisfy.
it('fails the readiness check on a reminder claim that owns neither subscription', function (): void {
    DB::table('subscription_reminder_sends')->insert([
        'subscription_id' => null,
        'organization_subscription_id' => null,
        'days' => 7,
        'period_key' => 'test-period',
        'created_at' => now(),
    ]);

    $this->artisan('organizations:check-schema-readiness')->assertExitCode(1);
});

it('passes the readiness check on a clean schema', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $this->artisan('organizations:check-schema-readiness')->assertSuccessful();
});

// Item 3 (ARCH-02). A bank-transfer invoice with no payable seller account is not an
// invoice; a half-identified seller is worse than none.
it('prints the seller requisites on the documents once they are configured', function (): void {
    config()->set('organizations.seller', [
        'legal_name' => 'EduGames MChJ',
        'tin' => '300123456',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'bank_name' => 'Ipoteka Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000000000000002',
        'director_name' => 'Direktor Ismi',
    ]);

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $invoice = ownerDecisionsInvoice((int) $organization->getKey(), (int) $licence->getKey());

    $data = app(OrganizationInvoiceService::class)->data($invoice, 'uz');

    expect($data['seller'])->not->toBeNull()
        ->and($data['seller']['bank_account'])->toBe('20208000000000000002');

    $html = view('pdf.organization-invoice', $data)->render();

    expect($html)->toContain('EduGames MChJ')
        ->toContain('20208000000000000002')
        ->toContain('300123456');
});

it('falls back to the app name when the seller requisites are incomplete', function (): void {
    config()->set('organizations.seller', [
        'legal_name' => 'EduGames MChJ',
        'tin' => '300123456',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'bank_name' => 'Ipoteka Bank',
        'bank_mfo' => '00123',
        // A missing account is exactly what makes the block unpayable.
        'bank_account' => '',
        'director_name' => 'Direktor Ismi',
    ]);

    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $invoice = ownerDecisionsInvoice((int) $organization->getKey(), (int) $licence->getKey());

    $data = app(OrganizationInvoiceService::class)->data($invoice, 'uz');
    $html = view('pdf.organization-invoice', $data)->render();

    expect($data['seller'])->toBeNull()
        ->and($html)->not->toContain('20208000000000000002')
        ->and($html)->toContain((string) config('app.name'));
});

it('keys the cached document on the seller block so a filled requisite is not served stale', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $invoice = ownerDecisionsInvoice((int) $organization->getKey(), (int) $licence->getKey());

    config()->set('organizations.seller.bank_account', '');
    $before = app(OrganizationInvoiceService::class)->documentPath($invoice, 'invoice', 'uz');

    config()->set('organizations.seller', [
        'legal_name' => 'EduGames MChJ',
        'tin' => '300123456',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'bank_name' => 'Ipoteka Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000000000000002',
        'director_name' => 'Direktor Ismi',
    ]);
    $after = app(OrganizationInvoiceService::class)->documentPath($invoice, 'invoice', 'uz');

    expect($after)->not->toBe($before);
});

// Item 4 (SEC-05). The acceptance record is evidence and is never removed; only the
// two network identifiers age out, on the window the published text states.
it('clears consent identifiers past the retention window and keeps the acceptance', function (): void {
    config()->set('legal.identifier_retention_days', 30);
    // The privacy text renders this number, so changing it changes the published text (REG-19) and
    // the archive has to be republished before an acceptance can seal itself against it.
    publishLegalArchive();

    $stale = User::factory()->create();
    $recent = User::factory()->create();
    $context = new ConsentContext('email', 'uz', '203.0.113.10', 'PestAgent/1.0');

    app(ConsentService::class)->recordAcceptance($stale, $context);
    app(ConsentService::class)->recordAcceptance($recent, $context);

    UserConsent::query()
        ->where('user_id', $stale->getKey())
        ->update(['accepted_at' => now()->subDays(31)]);

    $scrubbed = app(ConsentService::class)->scrubStaleIdentifiers();

    $staleRows = UserConsent::query()->where('user_id', $stale->getKey())->get();
    $recentRow = UserConsent::query()->where('user_id', $recent->getKey())->firstOrFail();

    expect($scrubbed)->toBe($staleRows->count())
        ->and($staleRows)->not->toBeEmpty()
        ->and($staleRows->every(fn (UserConsent $row): bool => $row->ip === null && $row->user_agent === null))->toBeTrue()
        // The acceptance itself survives — this is evidence, not telemetry.
        ->and($staleRows->every(fn (UserConsent $row): bool => $row->accepted_at !== null))->toBeTrue()
        ->and($recentRow->ip)->toBe('203.0.113.10');
});

it('renders the published retention window from the same config the sweep reads', function (): void {
    config()->set('legal.identifier_retention_days', 180);

    expect(LegalDocuments::identifierRetentionDays())->toBe(180);

    foreach (['uz', 'en', 'ru', 'de', 'es'] as $locale) {
        $this->get("/{$locale}/privacy")
            ->assertOk()
            ->assertSee('180')
            ->assertDontSee(':days');
    }
});

// Item 4 (ARCH-04). The organization admin sees member name, e-mail and usage, so the
// privacy policy has to name that recipient in every locale.
it('discloses the organization administrator as a recipient in every locale', function (): void {
    $needles = [
        'uz' => 'tashkilot administratorlari',
        'en' => 'administrators of that organization',
        'ru' => 'администраторы этой организации',
        'de' => 'Administratoren dieser Organisation',
        'es' => 'administradores de esa organización',
    ];

    foreach ($needles as $locale => $needle) {
        $section = data_get(trans('legal.pages.privacy', [], $locale), 'sections.5');
        $body = implode(' ', [(string) ($section['body'] ?? ''), ...($section['items'] ?? [])]);

        expect(Str::lower((string) $body))->toContain(Str::lower($needle));
    }
});

// A seated teacher is the population the disclosure above is about, so the console
// that shows the data must still be the one the disclosure describes.
it('shows a seated members name and email to the organization console', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create(['name' => 'Seated Teacher', 'email' => 'seated@example.test']);
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $teacher));

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/members')
        ->assertOk()
        ->assertSee('Seated Teacher')
        ->assertSee('seated@example.test');
});
