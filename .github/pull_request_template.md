## What changes for the user

<!-- One or two lines. -->

## Classification

<!-- Documentation | Bug Fix | Security | Refactor | Feature | Performance | Infrastructure | UI | Realtime -->

## Validation

<!-- Commands exactly as run, with their real result. Write `skipped: <reason>` for anything not run. -->

- [ ] `vendor/bin/pint --test`
- [ ] `vendor/bin/phpstan analyse --memory-limit=1G`
- [ ] `php artisan test --filter <...>` — test database proven `sqlite` / `:memory:`
- [ ] `npm run build` — UI changes only

## Risk

- [ ] Migrations are additive and forward-only; no destructive database command was run or added
- [ ] No secret, credential, token or raw PII in the diff
- [ ] Absent values fail closed — no nullable, optional, lapsed or unmatched case resolves to a permissive default
- [ ] Any new external origin is added to `SetSecurityHeaders.php` and `SecurityHeadersTest.php`
- [ ] UI changes ship all five locales (en/uz/ru/de/es), light and dark, mobile to wide

## Deploy notes

<!-- Migrations, env keys, cache clears, worker or scheduler requirements, feature-flag state. Write `none` if there are none. -->
