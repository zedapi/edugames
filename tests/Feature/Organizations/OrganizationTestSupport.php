<?php

namespace Tests\Feature\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Services\Organizations\OrganizationInvoiceAvailability;
use Illuminate\Support\Str;

/**
 * Shared fixtures for the organization suite: a school, a licence, and seated
 * teachers, built through the real models so every FK and index is exercised.
 */
class OrganizationTestSupport
{
    public static function runOut(OrganizationSubscription $licence): OrganizationSubscription
    {
        $licence->forceFill(['current_period_ends_at' => now()->subSecond(), 'ends_at' => now()->subSecond()])->save();

        return $licence->refresh();
    }

    /**
     * No configuration value opens the bank invoice, so a test of its papers and its
     * confirmation replaces the one class that answers for it.
     */
    public static function openInvoices(): void
    {
        app()->instance(OrganizationInvoiceAvailability::class, new class extends OrganizationInvoiceAvailability
        {
            public function isOpen(): bool
            {
                return true;
            }
        });
    }

    public static function teamPlan(): Plan
    {
        return Plan::query()->where('code', 'team')->firstOrFail();
    }

    public static function organization(?User $owner = null, array $attributes = []): Organization
    {
        $owner ??= User::factory()->create();

        $organization = Organization::query()->create(array_merge([
            'uuid' => (string) Str::uuid(),
            'name' => 'Test School',
            'slug' => 'test-school-'.Str::lower(Str::random(6)),
            'owner_user_id' => $owner->getKey(),
            'type' => 'school',
            'region_label' => 'Toshkent',
            'district_label' => 'Chilonzor',
            'contact_phone' => '+998901234567',
            'join_requires_approval' => true,
            'status' => 'active',
        ], $attributes));

        OrganizationMember::query()->create([
            'organization_id' => $organization->getKey(),
            'user_id' => $owner->getKey(),
            'role' => OrganizationRole::Owner->value,
            'seat_status' => SeatStatus::Removed->value,
            'joined_via' => 'admin',
        ]);

        return $organization;
    }

    public static function licence(Organization $organization, int $seats = 3, array $attributes = []): OrganizationSubscription
    {
        $plan = self::teamPlan();

        return OrganizationSubscription::query()->create(array_merge([
            'organization_id' => $organization->getKey(),
            'active_organization_id' => $organization->getKey(),
            'plan_id' => $plan->getKey(),
            'status' => OrganizationSubscriptionStatus::Active->value,
            'seats_paid' => $seats,
            'seats_used' => 0,
            'unit_price_minor' => 19_900_000,
            'total_price_minor' => 19_900_000 * $seats,
            'currency' => 'UZS',
            'billing_period' => 'yearly',
            'duration_months' => 12,
            'purchase_channel' => 'card',
            'current_period_starts_at' => now(),
            'current_period_ends_at' => now()->addYear(),
            'starts_at' => now(),
            'ends_at' => now()->addYear(),
        ], $attributes));
    }

    public static function member(Organization $organization, ?User $user = null, array $attributes = []): OrganizationMember
    {
        $user ??= User::factory()->create();

        return OrganizationMember::query()->create(array_merge([
            'organization_id' => $organization->getKey(),
            'user_id' => $user->getKey(),
            'role' => OrganizationRole::Teacher->value,
            'seat_status' => SeatStatus::Removed->value,
            'joined_via' => 'invite',
        ], $attributes));
    }
}
