<?php

use App\Enums\OrganizationInvoiceStatus;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationSubscription;
use App\Models\User;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

// CR-08. The release runs in chunks now. `chunkById` pages by id while the callback
// rewrites the column the query filters on, so a seat past the first page is exactly
// what a mis-paged sweep would leave holding an entitlement it no longer paid for.
it('releases every seat past the first chunk when the licence expires', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 60);

    $seats = app(SeatService::class);

    for ($i = 0; $i < 55; $i++) {
        $seats->activate(OrganizationTestSupport::member($organization));
    }

    expect((int) $licence->refresh()->seats_used)->toBe(55);

    app(OrganizationLicenceService::class)->expire(OrganizationTestSupport::runOut($licence));

    expect((int) $licence->refresh()->seats_used)->toBe(0)
        ->and($organization->members()->whereIn('seat_status', SeatStatus::seatConsumingValues())->count())->toBe(0);
});

// CR-09. The expiry sweep is lazy by id and each licence it visits leaves the result
// set as it is expired. A cursor that re-reads the shrinking set would skip rows.
it('expires every due licence when the sweep streams the due set', function (): void {
    $licences = collect(range(1, 4))->map(function (): OrganizationSubscription {
        $organization = OrganizationTestSupport::organization();

        return OrganizationTestSupport::licence($organization, 3, [
            'current_period_ends_at' => now()->subDay(),
            'ends_at' => now()->subDay(),
        ]);
    });

    $this->artisan('organizations:maintain')->assertExitCode(0);

    $licences->each(function (OrganizationSubscription $licence): void {
        expect($licence->refresh()->status->value)->toBe(OrganizationSubscriptionStatus::Expired->value);
    });
});

// CR-09. An unpaginated console grows with the school's history: the members screen
// keeps every released teacher, so page two has to exist and has to carry them.
it('paginates the members console instead of rendering every row', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 30);

    $names = collect(range(1, 28))->map(function (int $index) use ($organization): string {
        $name = 'Paged Teacher '.$index;
        OrganizationTestSupport::member($organization, User::factory()->create(['name' => $name]));

        return $name;
    });

    $first = $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/members')
        ->assertOk();

    $second = $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/members?page=2')
        ->assertOk();

    // 25 rows a page, and the owner's own membership takes one of them.
    $first->assertSee($names->first())->assertDontSee($names->last());
    $second->assertSee($names->last());
});

// CR-09. Same argument for the invoice ledger, which only ever grows.
it('paginates the billing invoice ledger', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 5);

    $numbers = collect(range(1, 14))->map(function (int $index) use ($organization, $licence): string {
        $number = 'INV-PAGE-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT);

        OrganizationInvoice::query()->create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organization->getKey(),
            'organization_subscription_id' => $licence->getKey(),
            'number' => $number,
            'kind' => 'licence',
            'status' => OrganizationInvoiceStatus::Issued->value,
            'seats' => 5,
            'unit_price_minor' => 19_900_000,
            'subtotal_minor' => 99_500_000,
            'vat_rate_bp' => 0,
            'vat_minor' => 0,
            'total_minor' => 99_500_000,
            'currency' => 'UZS',
            'issued_at' => now(),
            'due_at' => now()->addDays(5),
        ]);

        return $number;
    });

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing')
        ->assertOk()
        ->assertSee($numbers->last())
        ->assertDontSee($numbers->first());

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing?page=2')
        ->assertOk()
        ->assertSee($numbers->first());
});

// CR-12. The field offered the band ceiling while the server refuses anything above
// `seats_paid + added`, so the admin was sent to a validation error the input allowed.
it('caps the add-seats field at the headroom left on the licence', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 7);

    $max = (int) ($licence->plan->seat_max ?? config('organizations.seats_max_online', 99));

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing')
        ->assertOk()
        ->assertSee('id="added-seats" name="added_seats" type="number" min="1" max="'.($max - 7).'"', false);
});

// CR-12. The renewal figure can never drop below the seats in use — `setSeatsNext()`
// clamps there, and a field offering less states a figure that is silently rewritten.
it('floors the next-period seats field at the seats already in use', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 9);

    $seats = app(SeatService::class);
    $seats->activate(OrganizationTestSupport::member($organization));
    $seats->activate(OrganizationTestSupport::member($organization));
    $seats->activate(OrganizationTestSupport::member($organization));

    expect((int) $licence->refresh()->seats_used)->toBe(3);

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing')
        ->assertOk()
        ->assertSee('id="seats-next" name="seats_next" type="number" min="3"', false);
});

// CR-13. The line item stated "12 months" whatever the granted licence ran for, so an
// admin grant of any other duration printed a period the school never bought.
it('names the licence duration on the invoice line item instead of a fixed year', function (): void {
    $organization = OrganizationTestSupport::organization();
    $admin = User::factory()->create();

    $licence = app(OrganizationLicenceService::class)->grantByAdmin(
        $organization,
        OrganizationTestSupport::teamPlan(),
        4,
        6,
        $admin,
    );

    $invoice = OrganizationInvoice::query()->create([
        'uuid' => (string) Str::uuid(),
        'organization_id' => $organization->getKey(),
        'organization_subscription_id' => $licence->getKey(),
        'number' => 'INV-DURATION-1',
        'kind' => 'licence',
        'status' => OrganizationInvoiceStatus::Issued->value,
        'seats' => 4,
        'duration_months' => 6,
        'unit_price_minor' => 19_900_000,
        'subtotal_minor' => 79_600_000,
        'vat_rate_bp' => 0,
        'vat_minor' => 0,
        'total_minor' => 79_600_000,
        'currency' => 'UZS',
        'issued_at' => now(),
        'due_at' => now()->addDays(5),
    ]);

    $data = app(OrganizationInvoiceService::class)->data($invoice, 'en');

    expect($data['invoice']['duration_months'])->toBe(6)
        ->and(__('organization.documents.line_item', [
            'seats' => $data['invoice']['seats'],
            'months' => $data['invoice']['duration_months'],
        ], 'en'))->toBe('Team licence, 4 teacher places, 6 months');
});

// UI-08. Both destructive teacher actions used the OS dialog, which ignores the theme
// and states its buttons in the OS locale. The project pattern is the confirm modal.
it('confirms the two destructive teacher actions through the project modal', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5);

    $teacher = User::factory()->create();
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization, $teacher));

    $html = $this->actingAs($teacher)->get('/uz/dashboard')->assertOk()->getContent();

    expect($html)->not->toContain('window.confirm')
        ->and($html)->toContain('organization-leave-title');
});
