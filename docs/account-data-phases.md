# Account data phases

O-134: a deleted account closes at once, can be restored for `edugames.account_deletion.window_days`
days, and is then erased. This is the placement of **every** table that carries a `users` reference,
derived from the migrations rather than from memory: a table added later and left out of both phases
is the defect this list exists to catch.

Phases:

- **close** — what a closed account must stop being: public exposure, a live session or credential,
  an outbound channel, a seat in a live competition. A restore never brings these back.
- **erasure** — what only the account itself could see. It waits for the sweep, so a restore inside
  the window returns a usable account.
- **kept** — evidence the platform owes someone else: billing, consent, support, the organization's
  own records, and content published under O-102 and terms §4.

To re-derive the left two columns, list every `foreignId`/`unsignedBigInteger` column in
`database/migrations/**` and `database/schema/baseline/mysql.sql` whose name ends in `_id` and names a
user role (`user`, `owner`, `author`, `actor`, `reporter`, `invitee`, `host`, `guest`, `white`,
`black`, `assigned`, `held_seat`, `decided_by`, `accepted_by`, `invited_by`, `target`, `origin`), and
drop the tables a later migration dropped.

| Table | User column | Phase | Why |
| --- | --- | --- | --- |
| `admin_audit_logs` | `actor_user_id,target_user_id` | kept | the administrator's record |
| `ai_material_attempts` | `user_id` | erasure | the person's own generation history |
| `announcement_dismissals` | `user_id` | close | a UI cool-down |
| `auth_verification_codes` | `user_id` | close | a live credential, holding the address in plain text |
| `baraban_rosters` | `user_id` | erasure | the teacher's own class lists |
| `blog_post_reactions` | `user_id` | erasure | the person's own reactions |
| `blog_posts` | `author_id` | kept | editorial content by an administrator |
| `browser_push_subscriptions` | `user_device_id,user_id` | close | an outbound channel |
| `chess_arena_players` | `user_id` | close | a seat in a live competition |
| `chess_blocks` | `blocked_user_id,user_id` | close | moderation state |
| `chess_games` | `black_user_id,white_user_id` | close: player columns nulled | the game is another player record too |
| `chess_lesson_progress` | `user_id` | erasure | the person's own progress |
| `chess_ratings` | `user_id` | erasure | the person's own record |
| `chess_reports` | `reported_user_id,reporter_user_id` | close | moderation state |
| `content_sets` | `owner_id` | close trashed (unpublished), erasure deleted | published sets are kept under O-102 and terms section 4 |
| `daily_user_activity_stats` | `user_id` | close | analytics of this account |
| `daily_user_country_stats` | `user_id` | close | analytics of this account |
| `education_topics` | `user_id` | kept | catalogue content |
| `education_user_topics` | `user_id` | erasure | the person's own progress |
| `email_suppressions` | `user_id` | close: user link cleared | a bounced address may never be mailed again |
| `email_verification_reminders` | `user_id` | erasure | reminder state of a restorable account |
| `feature_credits` | `user_id` | erasure | an entitlement a restored account still holds |
| `feature_usages` | `user_id` | kept | the gift check reads it at erasure; counters, not identity |
| `free_game_rankings` | `user_id` | close | a public leaderboard; never returned by a restore |
| `game_builder_drafts` | `user_id` | erasure | an unpublished draft |
| `legacy_usernames` | `user_id` | erasure | it builds public redirect paths to the old handle |
| `lesson_ratings` | `user_id` | erasure | the person's own votes and comments |
| `library_book_events` | `user_id` | close | an activity log with its own retention |
| `library_book_saves` | `user_id` | erasure | the person's own bookmarks |
| `library_reading_progress` | `user_id` | erasure | the person's own progress |
| `login_events` | `user_device_id,user_id` | close | sign-in history, by id, address and identifier hash |
| `media_assets` | `user_id` | erasure | the images behind the content above, minus the keep-list |
| `notification_recipient_session_targets` | `user_device_id` | close: cascades with the device | keyed by the device row the close deletes |
| `notification_recipients` | `origin_user_device_id,user_id` | erasure | what the account received |
| `online_game_results` | `guest_user_id,host_user_id` | close | a live competition |
| `online_game_room_reports` | `reported_user_id,reporter_user_id` | close: filed by the account; erasure: filed against it | moderation state; a report against a restorable account stays |
| `online_game_rooms` | `guest_user_id,host_user_id` | close | a live competition |
| `online_quiz_room_players` | `user_id` | close | a live competition |
| `online_quiz_rooms` | `host_user_id` | close | a live competition |
| `online_quiz_subject_deletions` | `user_id` | close | an activity log |
| `online_quiz_subjects` | `user_id` | erasure | teacher content, kept while a restore is possible |
| `organization_audit_logs` | `actor_user_id,target_user_id` | kept | the organization's record |
| `organization_invites` | `accepted_by_user_id,invited_by_user_id` | kept | the organization's record |
| `organization_join_requests` | `decided_by_user_id,user_id` | kept | the organization's record |
| `organization_leads` | `assigned_admin_id` | kept | the sales record, not the account |
| `organization_members` | `held_seat_user_id,invited_by_user_id,user_id` | close: seat released | the seat is the organization's record; SeatService owns it |
| `organizations` | `owner_user_id` | kept | the organization itself |
| `payment_events` | `user_id` | kept | billing evidence |
| `payment_intents` | `user_id` | kept, client_ip and geoip cleared at erasure | billing evidence |
| `payment_methods` | `user_id` | close | a stored card credential, with its provider token |
| `payment_receipts` | `user_id` | erasure: files only | the PDF names the buyer; the row is payment evidence |
| `payments` | `user_id` | kept, client_ip and geoip cleared at erasure | billing and tax evidence |
| `plan_price_campaign_holds` | `user_id` | kept | campaign evidence behind a price that was charged |
| `premium_offer_suppressions` | `user_id` | close | a cool-down; the offer row itself is kept |
| `premium_offers` | `user_id` | kept | the discount evidence for the payments it sold |
| `profiles` | `user_id` | erasure: cleared | identity |
| `promo_code_redemptions` | `user_id` | kept | billing evidence |
| `reading_passages` | `user_id` | erasure: private only | a public passage is kept, exactly as a public set is |
| `reading_probes` | `user_id` | erasure | the person's own results |
| `referral_rewards` | `user_id` | kept | the record of what another account earned |
| `referrals` | `invitee_user_id,referrer_user_id` | kept | the record of what another account earned |
| `refund_requests` | `open_user_id,user_id` | kept | billing evidence |
| `saved_item_share_links` | `user_id` | close | public share tokens that ignore the owner state |
| `saved_items` | `user_id` | close trashed, erasure deleted | public exposure at close, the private copy at erasure |
| `search_documents` | `owner_id` | close | the account's own index rows; a restore re-indexes |
| `sessions` | `user_id` | close | the session rows the account signed in with |
| `social_accounts` | `user_id` | close | an outbound identity link |
| `subscriptions` | `user_id` | close: renewal ends, locally and at the provider | the row is billing evidence; the renewal mandate is not |
| `support_assignments` | `actor_id,assigned_admin_id` | kept | the operator's record |
| `support_feedback` | `user_id` | kept | support history |
| `support_participants` | `user_id` | kept | support history |
| `support_status_events` | `actor_id` | kept | the operator's record |
| `support_ticket_events` | `actor_id,assigned_admin_id` | kept | the operator's record |
| `support_tickets` | `assigned_admin_id,user_id` | kept | published as evidence in privacy section 5 |
| `telegram_connections` | `user_id` | close | an outbound channel |
| `telegram_link_challenges` | `user_id` | close | an outbound channel |
| `user_attributions` | `user_id` | close | marketing attribution of this account |
| `user_audit_logs` | `actor_user_id,user_id` | kept | the account's own security log, and O-163 proof of self-deletion |
| `user_consents` | `user_id` | close: identifiers scrubbed | the acceptance row is evidence and is never removed |
| `user_devices` | `user_id` | close | device records a restore never returns |
| `user_email_preference_events` | `user_id` | close: ip and locale cleared | the operator's record of why this address was mailed |
| `user_email_preferences` | `user_id` | erasure | deleting at close and restoring would re-subscribe an opt-out |
| `user_known_devices` | `last_user_device_id,user_id` | close | device records a restore never returns |
| `user_recent_searches` | `user_id` | close | search history |
