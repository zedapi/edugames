# EduGames admin panel UI/UX audit

Status: implementation baseline, 2026-12-10

## Audit findings

### Guest round experiment

- The previous card put 16 columns into one scrolling table. The user had to decode the experiment before seeing the outcome.
- Daily counters and cumulative unique-guest fields were visually mixed, so the “cumulative” list could be read as if all counters were cumulative.
- `—` was the only explanation for the control comparison when `exposed = 0`; this looked like a broken calculation instead of an expected “not enough data” state.
- Interaction diagnostics (modal and gate clicks) competed with the primary decision metrics.

Implemented response:

1. Put the experiment id and measurement definitions in one short callout.
2. Put cumulative arm summaries first: approximate guests and registration events.
3. Keep the daily table to the decision metrics: guests, page views, round starts, rounds/guest, limit reached, registrations, and next-day return.
4. Move exposure, modal, and gate-click details into a native expandable disclosure.
5. Disable conversion and significance calculations: registration events are not linked to exposed or bucketed guests, and the control arm does not record exposure. These counts do not establish comparable cohorts even when the denominator is nonzero.
6. Sum additive daily counters for the cumulative summary while keeping the HLL guest/exposed fields from the latest cumulative fold.

### Registered users by country

The existing country card answered “where were active requests made?” That is useful, but it does not answer “where are registered users from?”. A separate top-10 card now uses the profile country and excludes admin/deleted accounts through the dashboard user scope.

It includes:

- all-time, 90-day, and 30-day windows;
- total registered users, country count, and users without a selected country;
- top 10 countries with right-aligned numbers, share, and a compact meter;
- an “other countries” row so the top-10 list does not imply the remaining users disappeared.

### Webhook and payment events

- Webhook audit records are read-only and restricted to staff with payment access. The default triage filter and navigation badge both cover unfinished or refused deliveries from the last seven days; other records are available by removing the filter.
- Payment event records store an amount in minor units without recording the event's currency. The table previously divided every amount by 100 and showed it without a currency, which could misrepresent it. It now displays the recorded integer explicitly as minor units. A major-unit display would require reliable event-specific currency and exponent data.

## Coverage and limitations

- The navigation smoke test opens all 25 pages visible to a superadmin under the test configuration. Existing admin tests cover permission boundaries, user lifecycle, subscriptions, content, settings, dashboard and billing; webhook tests cover refusals, replay, signatures and audit payload handling.
- These automated checks do not constitute a visual or workflow audit of every form, role, feature-flag combination, or production data state. The navigation smoke test does not exercise write actions.
- The registered-country report uses the current country on each profile, including when a date filter is selected. It does not reconstruct the country at registration time.

## Design and measurement references

- GOV.UK Dashboard guidance: dashboards should communicate high-level indicators and use hierarchy, guidance, and concise explanations for exploration.
- GOV.UK Table guidance: use tables for row/column comparison, add captions and scoped headers, right-align numeric columns, and split large data where possible.
- Carbon Data Table guidance: keep titles and column labels concise, use progressive disclosure for supplementary information, and use pagination/toolbar patterns when a table grows.
- Google Analytics event guidance: keep event names consistent and use recommended events where they fit; custom events need disciplined naming and validation.
- GitHub community examples were used only as layout references; the implementation stays within the project’s existing Filament/Blade design tokens and does not add a new UI dependency.

## Follow-up plan

1. Add browser screenshots at desktop, tablet, and 360px widths to the admin QA suite.
2. Add a CSV export for the experiment and registered-country reports if operators need offline analysis.
3. Add a “last folded at” timestamp and explicit data freshness state to both reports.
4. Define and instrument a comparable randomized cohort and its unique registrations, then validate sample-size rules and confidence intervals before restoring statistical comparisons.
5. Review the event contract so `page_view`, `round_start`, exposure, gate clicks, registration, and next-day return are each defined once and remain mutually comparable.

## Acceptance criteria

- An operator can identify the winning/unknown state of the guest experiment without horizontally scanning the full diagnostic table.
- Conversion and p-values are unavailable until outcomes can be linked to the appropriate experimental cohort.
- The country report clearly says it uses registered profile country, not request-IP activity.
- No dashboard widget queries domain data for an admin with only `admin.access`.
- All admin strings remain parity-safe in Uzbek and English.
- Feature tests cover country grouping, date windows, admin exclusion, widget registration, and access gating.
