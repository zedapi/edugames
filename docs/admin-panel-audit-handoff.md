# Admin panel audit — handoff

Last updated: 2026-12-10

## Request and workspace

The user requested an EduGames admin-panel UI/UX and logic audit, especially the guest-round experiment and webhook events, plus a top-10 countries report for registered users. Work must stay in the separate worktree `/root/eg-wt/admin-panel-audit-20261210`, branch `feat/admin-panel-audit-20261210`, based on commit `a429bdb`. The original repository `/root/edugames-public` has unrelated user changes; preserve them. Changes in this worktree are uncommitted and have not been deployed.

## Implemented

- Redesigned the guest experiment dashboard into arm summaries, a daily table, and expandable diagnostics. Daily event counters are summed for the cumulative view; cumulative HLL guest and exposure counts come from the latest folded row.
- Removed conversion rates and the two-proportion test: registration events are not linked to the exposed or bucketed cohort, and exposure is not recorded for control. Existing data cannot support a reliable conversion or p-value. Reintroducing those requires a comparable randomized cohort and uniquely linked outcomes, plus statistical validation.
- Added the registered-users-by-country dashboard card, using the current country on user profiles, excluding admins and deleted accounts, with all-time/90-day/30-day filters and unknown/other groups. A filtered period reflects account creation date, not the country at registration time.
- In payment events, show the recorded integer amount as minor units, since the event record does not reliably retain its currency and dividing every value by 100 could mislead.
- Added regression tests and an admin-navigation smoke test. See `docs/admin-panel-ui-ux-audit.md` for findings, references, coverage and limitations.

## Validation

- With a temporary isolated Redis instance, `GuestExperimentMetricsTest.php` passed: 3 tests, 14 assertions. Redis was stopped after testing.
- The broad admin and billing-webhook run completed with exit code 0: 869 tests, 13,630 assertions. Eleven organization-admin tests and the navigation smoke test also passed. After the last country-query adjustment, the country and dashboard tests passed again.
- Standard and strict project PHPStan configurations, targeted Pint, `git diff --check`, and the frontend build passed. Tests emitted warnings about the missing worktree `.env`; test settings were supplied through environment and `phpunit.xml`.
- The smoke test opened 25 pages visible to a superadmin in the test configuration. It does not cover every role, form, feature flag, production-data scenario, or responsive visual workflow. Desktop/tablet/mobile browser review remains outstanding.

## Useful operational details

- Worktree dependencies: `vendor` was copied from the original checkout; `node_modules` points to the original checkout; `public/build` was built locally. These are ignored artifacts.
- PHP commands in this environment may require disabling OPcache/JIT and ionCube using the flags used in the session. Redis tests require socket access; the user authorized a temporary local Redis and testing.
- No instruction to commit, merge, or deploy has been given. Inspect `git status` and the diff before further work; preserve all existing changes.
