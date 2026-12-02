<?php

use App\Enums\EmailDomainStatus;
use App\Enums\EmailNotificationCategory;
use App\Enums\LibraryAccessLevel;
use App\Enums\OrganizationInvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;

/**
 * `AGENTS.md` -> `Lifecycle Tracing`: an absent case that resolves to a permissive
 * value is a defect, not a default. Each entry answers "which cases grant something".
 *
 * @return array<class-string, callable(mixed): bool>
 */
function permissiveCasePredicates(): array
{
    return [
        SubscriptionStatus::class => fn (SubscriptionStatus $case): bool => $case->grantsAccess(),
        OrganizationSubscriptionStatus::class => fn (OrganizationSubscriptionStatus $case): bool => $case->grantsAccess(),
        SeatStatus::class => fn (SeatStatus $case): bool => $case->consumesSeat(),
        OrganizationRole::class => fn (OrganizationRole $case): bool => $case->managesOrganization(),
        OrganizationInvoiceStatus::class => fn (OrganizationInvoiceStatus $case): bool => $case === OrganizationInvoiceStatus::Paid,
        // Transactional is the permissive one: it bypasses every consent rule and carries
        // no unsubscribe machinery, so bulk mail landing there reaches people who refused it.
        EmailNotificationCategory::class => fn (EmailNotificationCategory $case): bool => ! $case->isBulk(),
        // Free is the permissive one: it hands a book to anyone, entitlement unread.
        LibraryAccessLevel::class => fn (LibraryAccessLevel $case): bool => $case === LibraryAccessLevel::Free,
        // `Ok` is the only case that asserts a domain accepts mail. `Unknown` asserts
        // nothing and is the fallback on purpose: a verdict row nobody can read must not
        // stop mail to a real address (owner decision D4, EG-MAIL-02). Refusing on an
        // unreadable verdict would lock out every account whose row got garbled.
        EmailDomainStatus::class => fn (EmailDomainStatus $case): bool => $case === EmailDomainStatus::Ok,
    ];
}

it('never falls back to a permissive case for an unreadable value', function (string $enum, callable $isPermissive): void {
    foreach ([null, '', '   ', 'definitely-not-a-case', 'ACTIVE-ish'] as $unreadable) {
        $case = $enum::normalize($unreadable);

        expect($isPermissive($case))->toBeFalse(
            sprintf('%s::normalize(%s) returned the permissive case %s', $enum, var_export($unreadable, true), $case->name)
        );
    }
})->with(fn () => collect(permissiveCasePredicates())->map(fn ($p, $e) => [$e, $p])->values()->all());

it('keeps a readable value untouched', function (string $enum): void {
    foreach ($enum::cases() as $case) {
        expect($enum::normalize($case))->toBe($case)
            ->and($enum::normalize($case->value))->toBe($case);
    }
})->with(fn () => array_keys(permissiveCasePredicates()));

it('covers every enum that declares a normalize fallback', function (): void {
    $declared = collect(glob(app_path('Enums/*.php')) ?: [])
        ->map(fn (string $path): string => 'App\\Enums\\'.basename($path, '.php'))
        ->filter(fn (string $enum): bool => enum_exists($enum) && method_exists($enum, 'normalize'))
        ->values()
        ->all();

    expect(array_diff($declared, array_keys(permissiveCasePredicates())))->toBe([]);
});
