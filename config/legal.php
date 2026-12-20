<?php

return [
    'versions' => [
        'offer' => '2026-12-05',
        'refund' => '2026-09-10',
        'privacy' => '2026-12-11',
        'terms' => '2026-09-17',
        // 2026-12-20 is already published and a published version is never rewritten, so the
        // referral cookie clause — a second change to the same text on the same day — takes the
        // next label. Every reader parses a label as a date (`tests/Pest.php`), so a suffix is
        // not available, and a label dated ahead of its effect is explicitly allowed: deploy it
        // with `--legal-effective-at=2026-12-20`.
        'cookies' => '2026-12-21',
    ],

    // Days a consent record keeps the IP and User-Agent it was accepted with. The row
    // itself is evidence and is never removed — `legal:scrub-consent-identifiers`
    // clears only the two network identifiers, and the published privacy text renders
    // this same number so the disclosure cannot drift from the sweep.
    'identifier_retention_days' => env('LEGAL_CONSENT_IDENTIFIER_RETENTION_DAYS', 365),

    'consent_documents' => ['offer', 'privacy', 'terms'],

    // Re-consent gate for accounts that hold no acceptance of the current versions. Ships
    // inert: the majority of accounts pre-date consent capture, so the owner turns this on
    // deliberately rather than as a side effect of a release.
    // `enabled` is the master switch and `percentage` is how much of the population it reaches, so
    // enabling with the percentage at 0 asks nobody. Every existing account is missing at least one
    // current version, so a single flip would gate the whole signed-in population at once; the bucket
    // is by user id and stable, which keeps an account that saw the screen at 5% inside every later
    // step. Rolling back is the percentage, not a deploy.
    'reconsent' => [
        // Held by owner decision on 2026-08-31. While this is true the gate is unreachable
        // whatever `enabled` and `percentage` hold. There is no withdrawal beside it (O-112).
        'frozen' => (bool) env('LEGAL_RECONSENT_FROZEN', true),
        'enabled' => env('LEGAL_RECONSENT_ENABLED', false),
        'percentage' => env('LEGAL_RECONSENT_PERCENTAGE', 0),
    ],

    // Backfill for the accounts imported from the site this one replaces. The owner states
    // (2026-09-17, O-107) that the old platform carried the same offer, terms and privacy text and
    // took the same acceptance at its registration form, on both the e-mail and the Google route.
    // The row records that act at the account's own `created_at`, over the same
    // `consent_documents` at the same versions registration itself writes.
    'inferred' => [
        'via' => 'register',
        'registered_via' => ['email', 'google'],
    ],
];
