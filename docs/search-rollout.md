# Search index rollout

The search reader has three modes. `SEARCH_BLOB_READS_ENABLED=false` keeps the
original text predicate while the new columns and index are filled. Enabling it
uses both full-text indexes. `SEARCH_BLOB_ONLY=true` selects the new index alone
and has no effect while blob reads are disabled. Both switches default to false.

1. Deploy the additive columns and the new full-text index with both switches
   false. Check that the library catalogue's query counts still match its
   pre-release counts. Index creation can block writes to `search_documents`.
2. Before running a rebuild on a real MySQL database, obtain the owner's explicit
   approval for the target, affected scope, verified backup and rollback. The
   rebuild updates indexed documents and removes withdrawn subject documents,
   including subject documents whose source is missing. Run
   `php artisan search:rebuild --expect-deleted=education_subject` once approved.
   Check its per-type created/deleted counts and independently count null blobs
   for each still-reachable category, including null `search_title` projections.
   Confirm `APP_URL` (or `APP_PUBLIC_URL`) is set for the process that runs the
   rebuild: the cover URL is built from that origin, and a relative value is
   discarded, so every library document would be stored with a null `image_url`
   and no row would show a cover. Count non-null `image_url` for `library`.
   The projection stores folded title variants on separate lines so exact and
   prefix ranking work independently of grade facets and long body text. The
   alternate title also precedes the body in `search_blob` when needed, so the
   16,000-character cap cannot remove that spelling. Do not enable blob reads
   until the backfill is complete and the new full-text index is verified.
   The nightly schedule ships enabled, because it is the only reconciliation for a
   lost incremental job, and it cannot perform this prune unattended: while
   retired `education_subject` documents are still indexed and
   `--expect-deleted=education_subject` is absent, the command refuses before it
   mutates anything, exits non-zero and so raises the alert. The approved manual
   run clears the class once; every later nightly run proceeds with deleted=0.
   Two conditions have to hold for that to be true in a given environment.
   First, the shipped default only applies where the `.env` is silent: an
   environment whose `.env` still carries `SEARCH_SCHEDULED_REBUILD_ENABLED=false`
   from the earlier rollout keeps the schedule off, and a schedule that never runs
   raises no alert — remove that line (or set it to true) in each environment and
   verify the value from the booted configuration rather than from the file.
   Second, set `SEARCH_REBUILD_ALERT_EMAIL` and verify delivery **before** the
   deploy, not after: every nightly run between the deploy and the approved prune
   refuses, reconciling nothing and measuring no drift for any type, and without a
   recipient that window writes only `search.rebuild_alert_unconfigured`.
   `SEARCH_SCHEDULED_REBUILD_ENABLED=false` remains available to pause the
   schedule during an incident; while paused, incremental indexing continues but
   drift is not reconciled.
3. Enable `SEARCH_BLOB_READS_ENABLED` on staging and rebuild the configuration
   cache through the release procedure. Measure the seven subject searches,
   their block order and top-three compositions, the catalogue counts, and the
   latency and image-byte budgets in the brief. The relevance cap and dropdown
   floor are provisional until these measurements are recorded. Production
   deployment and activation need the owner's separate order.
4. After at least one full release cycle with a verified dual-index reader,
   enable `SEARCH_BLOB_ONLY`, measure the single-index ranking again, and keep
   the old index during the rollback window. Only after the owner approves the
   end of that window should the deferred migration in
   `database/migrations-deferred/` be applied with
   `php artisan migrate --path=database/migrations-deferred/2026_12_11_100200_drop_legacy_search_fulltext.php --force`.
   Its `down()` restores the old index; dropping the index closes rollback to
   code that still uses it until the index is rebuilt.

The thumbnail route is metered in its own limiter bucket (`library.covers`), not
in the shared `media.images` bucket: 600/min per address, plus 300/min per
identity for a client that already carries a session user or a guest-binding
hash. The route drops `StartSession`, so it mints no identity of its own and a
cold anonymous client is bounded by the address leg alone. cover URLs are public and one per book, so a catalogue sweep would
otherwise refuse every other image on the page from the same address. Staging
must price the real cold-miss rate before these ceilings are treated as final.
The thumbnail route reads an existing session without writing a session cookie;
published thumbnails may be cached for 60 seconds. Unpublished thumbnails are
private and not stored by shared caches. A withdrawn book is checked before any
cached thumbnail is returned. The CDN caches 404 responses for `.webp` by default, so a
cover refused while its book was unpublished can keep answering 404 at the edge for a
few minutes after publication; purge the prefix if a newly published cover stays blank. Blog covers remain placeholders; video thumbnails
retain their external URLs and are counted separately from the cover budget.

The 2026-12-11 local production build measured 288,185 bytes for the CSS entry
and 255,374 bytes for the JS entry, uncompressed. The JS entry also emits a
2,553-byte CSS chunk. These are entry-file sizes only, not a network measurement
of the full shell or a substitute for the staging image and cache budgets.

Zero-result events contain only a folded-query hash, token count, locale and
type. The privacy policy's sections 2 and 3 cover operational records and
diagnosis of technical problems (`lang/uz/legal.php`, privacy sections). The
production configuration inspected on 2026-12-11 used the daily log at `info`
with a 14-day retention; recheck it at release.

Set `SEARCH_REBUILD_ALERT_EMAIL` to the owner's chosen operations recipient and
verify mail delivery on staging before relying on scheduled rebuild alerts. An
unset or invalid address is logged as `search.rebuild_alert_unconfigured`;
transport failure is logged without the provider's error text.
