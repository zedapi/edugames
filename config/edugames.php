<?php

use App\Support\UploadPolicy;

/*
|--------------------------------------------------------------------------
| Layering rules
|--------------------------------------------------------------------------
|
| .env      -> secrets, credentials and per-environment infrastructure only.
| config    -> product constants that never differ between environments.
| AppSetting-> business values an operator may change at runtime. Those are
|              overridden on top of this file by AdminSettingsService, so the
|              values below act as the pre-admin default.
|
*/

$envString = static function (string $key, ?string $default = null): ?string {
    $value = env($key, $default);

    if (is_string($value)) {
        $value = trim($value);
    }

    return $value === '' ? $default : $value;
};

$envInt = static function (string $key, int $default) use ($envString): int {
    $value = $envString($key);

    return $value === null || ! is_numeric($value) ? $default : max(1, (int) $value);
};

$envList = static function (string $key): array {
    return array_values(array_filter(array_map('trim', explode(',', (string) env($key, '')))));
};

$isProduction = env('APP_ENV', 'production') === 'production';

return [
    'legacy' => [
        'csrf_key' => env('LEGACY_APP_CSRF_KEY'),
    ],

    'seo' => [
        // Admin-managed: Settings -> SEO.
        'index' => $isProduction,
        // The legacy 301 map. Off switches the whole redirect layer without a deploy
        // and without touching the rows, which a rollback would otherwise have to.
        'legacy_redirects' => (bool) env('LEGACY_REDIRECTS_ENABLED', true),
        'robots' => 'index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1',
        'social_image' => 'images/social/og-default-20261202.png',
        'theme_color' => '#16d6eb',
        'alternate_names' => ['EduGames', 'Edu Games', 'EduGames UZ'],
        'sitemap_paths' => [
            '/',
            '/about',
            '/faq',
            '/contact',
            '/blog',
            '/materials/public',
            '/pricing',
            '/public-offer',
            '/refund',
            '/privacy',
            '/terms',
            '/cookies',
            '/games/ratings',
        ],
        'noindex_routes' => [
            'dashboard',
            'referrals.link',
            'referrals.invite',
            'profile',
            'search.index',
            'error-403',
            'error-404',
            'error-429',
            'error-500',
            'error-503',
            'login',
            'register',
            'forgot-password',
            'forgot-password.verify',
            'forgot-password.reset',
            'register.verify',
            'email.unsubscribe',
            'email.unsubscribe.confirm',
            'email.resubscribe',
            'organizations.join.show',
            'games.online.create',
            'games.online.room',
            'games.online.invite',
            'games.online.watch',
            // The quiz hub and its `/subjects` twin list the signed-in author's own subjects and
            // send a guest to login; the room is a near-copy of the live page with nothing of its
            // own to rank. Only `games.online-quiz.live` stays indexable here.
            'games.online-quiz.hub',
            'games.online-quiz.subjects.index',
            'games.online-quiz.room',
            'games.guest-gate.google',
            'games.guest-gate.register',
            'games.guest-gate.login',
            'games.tug-of-war.demo.questions',
            'games.tug-of-war.questions',
            'games.baraban.questions',
            'games.jeopardy.board',
            'materials.shared',
            'materials.shared.token',
            'materials.public.show',
            // The catalogue and the detail page stay indexable; the reader is a per-viewer
            // surface behind an entitlement and has nothing a crawler may keep.
            'library.read',
            // Archived legal versions are near-copies of the live document they link back to.
            'legal.archive.changes',
            'legal.archive.index',
            'legal.archive.show',
        ],
    ],

    // Env-only on purpose: an admin row that beat this config would change the arm
    // shares of a running experiment, and a gate that refuses players while nothing is
    // measured is worse than no gate at all.
    'guest_round_quota' => [
        'counting_enabled' => (bool) env('GUEST_ROUND_QUOTA_COUNTING_ENABLED', false),
        'gate_enabled' => (bool) env('GUEST_ROUND_QUOTA_GATE_ENABLED', false),
        'limit' => $envInt('GUEST_ROUND_QUOTA_LIMIT', 3),
        'unbound_behaviour' => env('GUEST_ROUND_QUOTA_UNBOUND', 'allow'),
        'soft_reshow_every' => (int) env('GUEST_ROUND_QUOTA_SOFT_RESHOW_EVERY', 6),
        'soft_max_shows_per_day' => (int) env('GUEST_ROUND_QUOTA_SOFT_MAX_SHOWS', 3),
        'experiment' => [
            'id' => env('GUEST_QUOTA_EXPERIMENT_ID', 'guest-gate-2026-12'),
            // Never config('app.key'): a key rotation would re-randomise every guest
            // mid-run and silently destroy the experiment.
            'salt' => env('GUEST_QUOTA_EXPERIMENT_SALT', ''),
            'shares' => [
                'soft' => (int) env('GUEST_QUOTA_SHARE_SOFT', 500),
                'hard' => (int) env('GUEST_QUOTA_SHARE_HARD', 500),
            ],
        ],
    ],

    // Admin-managed: Settings -> Analytics. The env values remain the bootstrap
    // default so an existing deployment keeps working before the first save.
    'analytics' => [
        'enabled' => (bool) env('ANALYTICS_ENABLED', $isProduction),
        'google_measurement_id' => env('GOOGLE_ANALYTICS_MEASUREMENT_ID'),
        'yandex_metrika_id' => env('YANDEX_METRIKA_ID'),
        'yandex' => [
            'webvisor' => (bool) env('YANDEX_METRIKA_WEBVISOR', false),
            'clickmap' => (bool) env('YANDEX_METRIKA_CLICKMAP', true),
        ],
        // Owner-only switch (C-26, GA-5): deliberately absent from AdminSettingsService so
        // no admin save turns on the site-wide identifier, page views and guest counting.
        'visitor_cookie_enabled' => (bool) env('ANALYTICS_VISITOR_COOKIE_ENABLED', false),
        'guest_excluded_asns' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('ANALYTICS_GUEST_EXCLUDED_ASNS', '45102')),
        ))),
        'user_country_retention_days' => 365,
        'available_since' => [
            'unique_logins' => '2026-10-09',
            'page_views' => env('ANALYTICS_VISITOR_COOKIE_SINCE', '2026-10-09'),
        ],
    ],

    // Campaign attribution. Ships on: a capture path that ships disabled is a gate nobody
    // turns on, and this one answers which campaign produced an account. Deliberately absent
    // from AdminSettingsService, as `analytics.visitor_cookie_enabled` is, so no admin save
    // starts or stops a tracking surface.
    'attribution' => [
        'enabled' => (bool) env('ATTRIBUTION_ENABLED', true),
        'cookie' => 'edugames_attr',
        // 90 days is Google Analytics' default key-event lookback for everything but an
        // acquisition event, and it "also applies to session attribution"
        // (support.google.com/analytics/answer/10597962). Reset on each recorded touch, so a
        // browser with no campaign arrival for 90 days keeps nothing.
        'cookie_days' => 90,
        'payload_max_bytes' => 512,
        'value_max_length' => 255,
        // Hosts whose referral is this platform's own, so a staging hop or a locale redirect
        // never reads as an external referral.
        'internal_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ATTRIBUTION_INTERNAL_HOSTS', 'edugames.uz,lara.edugames.uz')),
        ))),
        'available_since' => env('ATTRIBUTION_AVAILABLE_SINCE', '2026-12-20'),
    ],

    // Member referrals. The capture half stores a cookie keyed to a person, so `enabled` lives
    // here and not in AdminSettingsService, for the reason the attribution block above states.
    // It ships off: owner decision 2026-12-20 keeps production dark until the owner asks, and a
    // flag defaulting on would make that promise unenforceable.
    'referral' => [
        'enabled' => (bool) env('REFERRAL_ENABLED', false),
        'cookie' => 'edugames_ref',
        // 30 days is Google Analytics' default lookback for an acquisition key event, the class
        // a registration belongs to (support.google.com/analytics/answer/10597962). Shorter than
        // the attribution cookie's 90 on purpose: a registration 45 days after an invite click is
        // credited to the campaign and not to the referrer, and the invite page says so.
        'window_days' => 30,
        'reward_plan_code' => 'plus',
        // Owner decision 2026-12-20: one unit of each metered allowance per qualified invite.
        // O-483 (2026-12-21) drops `game_set`: a credit raises the creation ceiling only, while
        // ContentFreeze ranks editability on the plan's own limit, so a credit-funded set put the
        // owner's oldest set into read-only. The invite copy names the four that remain.
        'credits' => [
            'worksheet' => 1,
            'math_crossword' => 1,
            'crossword' => 1,
            'topic' => 1,
        ],
        // Owner decision 2026-12-20: 30 days of PLUS on every fifth qualified invite, repeating
        // at 5, 10, 15, 20 with no ceiling but the caps below.
        'plus_interval' => 5,
        'plus_days' => 30,
        'invitee_credits' => 0,
        'max_qualified_per_day' => 10,
        'max_qualified_total' => 100,
        'available_since' => env('REFERRAL_AVAILABLE_SINCE', '2026-12-20'),
    ],

    'auth' => [
        'verification_code_ttl_minutes' => 15,
        'verification_code_max_attempts' => 3,
        'password_reset_code_max_attempts' => 20,
        'verification_reminder' => [
            'first_after_hours' => 24,
            'second_after_hours' => 72,
            'max_age_hours' => 24 * 7,
            'per_run_limit' => 50,
        ],
        'known_device_cookie' => [
            'name' => 'edugames_known_device',
            'minutes' => 60 * 24 * 365,
        ],
        'remember_lifetime_cookie' => 'edugames_remember_lifetime',
    ],

    // O-134: a deleted account closes at once, can be restored for 30 days, and is then erased.
    // `enabled` gates the whole lifecycle: while it is false the deletion purges exactly what it
    // purged before this build, no restore door opens and the sweep erases nothing, so the
    // published privacy text stays true until the text and this flag ship together.
    'account_deletion' => [
        'enabled' => (bool) env('ACCOUNT_DELETION_WINDOW_ENABLED', false),
        // The privacy text renders this number, and a published legal version is hashed, so it is
        // frozen with the text once that version is published.
        'window_days' => (int) env('ACCOUNT_DELETION_WINDOW_DAYS', 30),
        // Accounts closed before this date are never swept: they were deleted under the old,
        // irreversible promise, and erasing them is a mass change needing the owner's approval.
        'effective_from' => env('ACCOUNT_DELETION_EFFECTIVE_FROM'),
        'fingerprint_secret' => env('ACCOUNT_FINGERPRINT_SECRET'),
        'fingerprint_key_version' => (int) env('ACCOUNT_FINGERPRINT_KEY_VERSION', 1),
        // Rotation keeps the old secrets here as `<version>:<secret>` pairs: dropping one
        // un-matches every fingerprint written under it, which is a second gift per address.
        'fingerprint_retired_secrets' => env('ACCOUNT_FINGERPRINT_RETIRED_SECRETS'),
    ],

    'recaptcha' => [
        // Security gate: stays in .env so it cannot be turned off from the admin UI.
        'enabled' => env('APP_ENV') !== 'testing' && (bool) env('RECAPTCHA_ENABLED', false),
        'site_key' => env('RECAPTCHA_SITE_KEY'),
        'secret_key' => env('RECAPTCHA_SECRET_KEY'),
        'verify_url' => 'https://www.google.com/recaptcha/api/siteverify',
        'timeout' => 3,
        'fail_open' => false,
        'score_threshold' => 0.5,
        'allowed_hostnames' => $envList('RECAPTCHA_ALLOWED_HOSTNAMES'),
        'actions' => [
            'login' => 'auth_login',
            'register' => 'auth_register',
            'register_verify' => 'auth_register_verify',
            'register_resend' => 'auth_register_resend',
            'password_request' => 'auth_password_request',
            'password_verify' => 'auth_password_verify',
            'password_reset' => 'auth_password_reset',
        ],
        'thresholds' => [
            'auth_login' => 0.4,
            'auth_register' => 0.5,
            'auth_register_verify' => 0.5,
            'auth_register_resend' => 0.6,
            'auth_password_request' => 0.6,
            'auth_password_verify' => 0.5,
            'auth_password_reset' => 0.5,
        ],
    ],

    // Kutubxona (library). The flag gates route registration, the nav entry, the
    // sitemap and the search index; resolve it before any query, never after.
    'library' => [
        'frozen' => (bool) env('LIBRARY_FROZEN', true),
        'enabled' => (bool) env('LIBRARY_ENABLED', false),
        // Exactly the CDN's document ceiling of 104792064 bytes (2026-12-05), in KB. The
        // local limit must never be looser than the remote one, or a rejectable upload
        // fails opaquely at the far end instead of here. Both importers read this key.
        // The owner's corpus tops out at 104397184 bytes, so nothing is refused unless
        // Cloudflare's own 100 MB body cap turns out to be decimal rather than binary --
        // an open question that one real upload settles.
        'pdf_max_kb' => (int) env('LIBRARY_PDF_MAX_KB', 102336),
        'per_page' => 12,
        'event_retention_days' => (int) env('LIBRARY_EVENT_RETENTION_DAYS', 90),
        // Charging is on, per title, by the owner's decision of 2026-12-05. The
        // repository default stays off until that owner asks for the staging unfreeze.
        // The enum and the column keep both levels; what this gates is an operator's
        // ability to choose the paid one. A paid title is refused while this is off,
        // never downgraded to free.
        'paid_access_enabled' => (bool) env('LIBRARY_PAID_ACCESS_ENABLED', false),
        // A guest may read the first pages of a published free book. The bound travels
        // inside the signed CDN scope (`pages:N`), so the browser never holds a page it
        // is not allowed to show. Ships off; `LibraryAccessService::previewPages()` is
        // the only reader of these keys.
        'guest_preview' => [
            'enabled' => (bool) env('LIBRARY_GUEST_PREVIEW_ENABLED', false),
            'pages' => (int) env('LIBRARY_GUEST_PREVIEW_PAGES', 5),
            'books_per_day' => (int) env('LIBRARY_GUEST_PREVIEW_BOOKS_PER_DAY', 3),
            // An abuse ceiling, not a product limit (O-359): a shared school address
            // must never meet it. `0` disables the per-address count.
            'books_per_day_ip' => (int) env('LIBRARY_GUEST_PREVIEW_BOOKS_PER_DAY_IP', 2000),
            // `allow` or `refuse`, the live guest-quota vocabulary.
            'unbound_behaviour' => env('LIBRARY_GUEST_PREVIEW_UNBOUND', 'refuse'),
        ],
    ],

    'media' => [
        'avatar_url_ttl_minutes' => 30,
        // Admin-managed: Settings -> Limits. Also drives games.* and support.* ceilings.
        'photo_max_kb' => UploadPolicy::configuredImageMaxKb(),
        'cdn' => [
            'enabled' => (bool) env('CDN_MEDIA_ENABLED', false),
            'base_url' => rtrim((string) $envString('CDN_MEDIA_BASE_URL', 'https://cdn.edugames.uz'), '/'),
            'internal_url' => rtrim((string) $envString('CDN_MEDIA_INTERNAL_URL', $envString('CDN_MEDIA_BASE_URL', 'https://cdn.edugames.uz')), '/'),
            'hmac_secret' => env('CDN_MEDIA_HMAC_SECRET'),
            // Machine-specific: Windows dev boxes need an explicit bundle, Linux hosts
            // use the system trust store. The only CDN knob that must stay in .env.
            'ca_bundle' => env('CDN_MEDIA_CA_BUNDLE'),
            // Serving uploads while the CDN is unreachable would be a security downgrade,
            // so it is a constant rather than something an operator can flip.
            'fail_open' => false,
            'api_prefix' => '/api/v1',
            'timeout' => 60,
            'connect_timeout' => 10,
            'web_budget_seconds' => 45,
            'poll_ready_attempts' => 8,
            'poll_ready_sleep_ms' => 250,
            // The CDN's own per-user upload ceiling. Bulk writers pace themselves
            // against it because CdnMediaClient never retries a 429.
            'uploads_per_minute' => 30,
        ],
    ],

    // Public, immutable CDN-hosted brand assets used by outbound email and
    // structured data. Emptying an override falls back to the local mail.asset
    // route via App\Support\BrandAssets so a blank value never breaks logos.
    'branding' => [
        'logo_black_url' => env('BRAND_LOGO_BLACK_URL', 'https://cdn.edugames.uz/f/5d7527ed-cd0d-4cc8-b0f2-eedb1943dfeb.png'),
        'logo_white_url' => env('BRAND_LOGO_WHITE_URL', 'https://cdn.edugames.uz/f/1dd11ffa-1285-4b62-81e7-8835bfb52e54.png'),
        'icon_black_url' => env('BRAND_ICON_BLACK_URL', 'https://cdn.edugames.uz/f/0934a503-7355-4415-8ad2-3e6e823e8d23.png'),
        'icon_white_url' => env('BRAND_ICON_WHITE_URL', 'https://cdn.edugames.uz/f/80afbfe6-71d2-4513-b194-1ad9bc7270c6.png'),
    ],

    'materials' => [
        'share_links' => [
            // Admin-managed: Settings -> Limits.
            'default_days' => 30,
            'token_bytes' => 24,
        ],
    ],

    'mail' => [
        'http_verify' => ! (bool) env('MAIL_ALLOW_INSECURE_TLS', false),
        // Full IPv4 addresses this platform sends from, never a network prefix: a prefix
        // also matches a receiving server in the same range. A bounce quoting one of them
        // is the receiving side rejecting this host's reputation rather than the
        // recipient's mailbox, so it may never become a permanent recipient-side
        // suppression. Anything that is not an address is dropped and matches nothing.
        'sending_ips' => $envList('MAIL_SENDING_IPS') ?: ['144.76.201.78'],
        // Ships disabled: a `dead` verdict may only block mail once the initial
        // sweep has seeded a verdict for every domain already in use.
        'domain_guard_enabled' => (bool) env('EMAIL_DOMAIN_GUARD_ENABLED', false),
        'domain_nameserver' => $envString('EMAIL_DOMAIN_NAMESERVER'),
        'domain_lookup_timeout' => (float) env('EMAIL_DOMAIN_LOOKUP_TIMEOUT', 3.0),
        'domain_recheck_ok_days' => (int) env('EMAIL_DOMAIN_RECHECK_OK_DAYS', 1),
        'domain_recheck_dead_hours' => (int) env('EMAIL_DOMAIN_RECHECK_DEAD_HOURS', 1),
    ],

    'notifications' => [
        'email' => [
            // Ships disabled. Bulk mail is only compliant once SPF, DKIM and
            // DMARC are enforced for the sending domain, so the switch is the
            // owner's to throw, not a default.
            'broadcast_enabled' => (bool) env('BROADCAST_EMAIL_ENABLED', false),
            'broadcast_frozen' => (bool) env('BROADCAST_EMAIL_FROZEN', true),
            'unsubscribe_mailbox' => $envString('BROADCAST_EMAIL_UNSUBSCRIBE_MAILBOX'),
            // Shared secret for the sending provider's bounce/complaint webhook.
            // Unset closes the endpoint with a 404 rather than accepting anything.
            'webhook_secret' => $envString('BROADCAST_EMAIL_WEBHOOK_SECRET'),
            // Sizing is set by the receiving side, not by the sending server.
            // mail.edugames.uz is one Postfix host on one IP, so a burst of tens
            // of thousands is what earns a 4.7.0 rate deferral from Gmail and
            // costs the domain the transactional mail it also carries. Both
            // ceilings are per-process-safe counters, not advisory.
            'per_minute' => $envInt('BROADCAST_EMAIL_PER_MINUTE', 60),
            'daily_limit' => $envInt('BROADCAST_EMAIL_DAILY_LIMIT', 500),
            // A suppression is kept this long after it was recorded; the sweep
            // drops older rows so the hash list does not grow without a bound.
            'suppression_retention_days' => max(30, (int) env('BROADCAST_EMAIL_SUPPRESSION_RETENTION_DAYS', 730)),
        ],
        'browser_push' => [
            'enabled' => (bool) env('BROWSER_PUSH_ENABLED', false),
            'ttl_seconds' => max(60, (int) env('BROWSER_PUSH_TTL_SECONDS', 86400)),
            'batch_size' => max(1, min(1000, (int) env('BROWSER_PUSH_BATCH_SIZE', 200))),
            'http_verify' => (bool) env('BROWSER_PUSH_HTTP_VERIFY', true),
            'ca_bundle' => $envString('BROWSER_PUSH_CA_BUNDLE', $envString('CDN_MEDIA_CA_BUNDLE')),
            'vapid' => [
                'subject' => env('BROWSER_PUSH_VAPID_SUBJECT'),
                'public_key' => env('BROWSER_PUSH_VAPID_PUBLIC_KEY'),
                'private_key' => env('BROWSER_PUSH_VAPID_PRIVATE_KEY'),
            ],
        ],
        'telegram' => [
            'enabled' => (bool) env('TELEGRAM_NOTIFICATIONS_ENABLED', false),
            'bot_token' => env('TELEGRAM_BOT_TOKEN'),
            'bot_username' => env('TELEGRAM_BOT_USERNAME'),
            'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
            'api_url' => 'https://api.telegram.org',
            'link_ttl_minutes' => 10,
            'manual_code_length' => 8,
            // Wrong manual codes tolerated per Telegram identity before the bot
            // stops accepting them for `manual_code_decay_minutes`.
            'manual_code_max_attempts' => 5,
            'manual_code_decay_minutes' => 15,
            // A /stop must be repeated inside this window to revoke, so a stray
            // tap never disconnects a chat on its own.
            'stop_confirm_ttl_seconds' => 300,
            'http_verify' => true,
            // Only needed where the system trust store is unusable (e.g. a Windows
            // dev box); mirrors the browser-push and CDN clients.
            'ca_bundle' => $envString('TELEGRAM_CA_BUNDLE', $envString('CDN_MEDIA_CA_BUNDLE')),
            'timeout_seconds' => 10,
            'allowed_categories' => ['billing', 'system'],
        ],
    ],

    'game_online' => [
        'token_secret' => env('GAME_ONLINE_TOKEN_SECRET'),
        'token_ttl_seconds' => min(300, max(120, (int) env('GAME_ONLINE_TOKEN_TTL_SECONDS', 300))),
        'internal_secret' => env('GAME_ONLINE_INTERNAL_SECRET'),
        // Optional comma-separated IP/CIDR allowlist for the internal question
        // endpoints (in addition to the shared secret). Empty = secret only.
        'internal_allowlist' => env('GAME_ONLINE_INTERNAL_ALLOWLIST', ''),
        'app_url' => env('GAME_ONLINE_APP_URL', env('APP_URL')),
        'socket_url' => env('GAME_ONLINE_SOCKET_URL'),
        'socket_path' => env('GAME_ONLINE_SOCKET_PATH', '/socket.io'),
        'socket_scheme' => env('GAME_ONLINE_SOCKET_SCHEME'),
        'host' => env('GAME_ONLINE_HOST', '127.0.0.1'),
        'port' => (int) env('GAME_ONLINE_PORT', 3100),
        // The public-room directory. The Node server reads the same env keys
        // from process.env, so the key name is what keeps the two readers equal.
        'public_rooms_enabled' => (bool) env('GAME_ONLINE_PUBLIC_ROOMS_ENABLED', false),
        'public_lobby_max' => (int) env('GAME_ONLINE_PUBLIC_LOBBY_MAX', 200),
        'public_lobby_page' => (int) env('GAME_ONLINE_PUBLIC_LOBBY_PAGE', 20),
        'public_wait_timeout_seconds' => (int) env('GAME_ONLINE_PUBLIC_WAIT_TIMEOUT_SECONDS', 600),
    ],

    'online_quiz' => [
        'token_secret' => env('ONLINE_QUIZ_TOKEN_SECRET'),
        'token_ttl_seconds' => min(300, max(120, (int) env('ONLINE_QUIZ_TOKEN_TTL_SECONDS', 300))),
        // 10800 is the relay's own HARD_CAP_MS, and the read mirrors its `parseInt`/`toInt` so the
        // origin never rejects a lifetime the relay would mint
        'media_grant_ttl_seconds' => (static function (): int {
            $raw = env('ONLINE_QUIZ_MEDIA_GRANT_TTL_SECONDS');
            $raw = is_string($raw) || is_int($raw) ? (string) $raw : '';
            $leading = preg_match('/^\s*[+-]?\d+/', $raw, $matches) === 1;

            return min(10800, max(300, $leading ? (int) $matches[0] : 10800));
        })(),
        'socket_url' => env('ONLINE_QUIZ_SOCKET_URL'),
        'socket_path' => env('ONLINE_QUIZ_SOCKET_PATH', '/socket.io-quiz'),
        'socket_scheme' => env('ONLINE_QUIZ_SOCKET_SCHEME'),
        'host' => env('ONLINE_QUIZ_HOST', '127.0.0.1'),
        'port' => (int) env('ONLINE_QUIZ_PORT', 3200),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI'),
        'scopes' => ['openid', 'email', 'profile'],
        'one_tap_registration' => (bool) env('GOOGLE_ONE_TAP_REGISTRATION', false),
    ],

    // Admin-managed: Settings -> Social.
    'social_links' => [
        'telegram' => [
            'href' => env('SOCIAL_TELEGRAM_URL'),
        ],
        'instagram' => [
            'href' => env('SOCIAL_INSTAGRAM_URL'),
        ],
        'facebook' => [
            'href' => env('SOCIAL_FACEBOOK_URL'),
        ],
        'youtube' => [
            'href' => env('SOCIAL_YOUTUBE_URL'),
        ],
        'x' => [
            'href' => env('SOCIAL_X_URL', 'https://x.com/edugamesuz'),
        ],
    ],

    // Admin-managed: Settings -> Contact.
    'contact' => [
        'public_email' => 'support@edugames.uz',
        // Where contact-form submissions are delivered. Defaults to the public
        // email shown on the page so the two never drift apart.
        'inbox' => 'support@edugames.uz',
        'telegram_handle' => '@edugamesuz',
        'telegram_url' => env('SOCIAL_TELEGRAM_URL', 'https://t.me/edugamesuz'),
        // Staff chat that receives a "new contact message" ping. The ping carries the
        // record id and the panel link only, never the sender's name, address or text,
        // so no personal data reaches Telegram. Empty disables the ping.
        'telegram_chat_id' => env('TELEGRAM_CONTACT_CHAT_ID'),
        'retention_days' => 365,
        'prune_enabled' => (bool) env('CONTACT_MESSAGE_PRUNE_ENABLED', false),
    ],

    // Admin-managed: Settings -> Security.
    'security' => [
        'registration_enabled' => true,
        'frontend_enabled' => false,
        // How long a session's proof of identity stays fresh enough for
        // takeover-sensitive actions such as rebinding a Telegram account.
        'recent_auth_seconds' => (int) env('RECENT_AUTH_SECONDS', 900),
        // NIST SP 800-63B AAL1 expects reauthentication at least every 30 days,
        // so "keep me signed in" stops well short of Laravel's 400-day default.
        'remember_me_days' => (int) env('REMEMBER_ME_DAYS', 30),
        // Telegram's FRESH_RESET_AUTHORISATION_FORBIDDEN window: a session
        // authenticated less than this ago cannot end other sessions, so a
        // stolen fresh sign-in cannot lock the owner out. 0 disables the gate.
        'session_revocation_freshness_hours' => (int) env('SESSION_REVOCATION_FRESHNESS_HOURS', 24),
        // Retention for the user action audit trail (docs/ai/audit-logging.md).
        // Window and enablement set by the owner on 2026-09-07.
        'audit_log_retention_days' => (int) env('AUDIT_LOG_RETENTION_DAYS', 730),
        'audit_log_prune_enabled' => (bool) env('AUDIT_LOG_PRUNE_ENABLED', true),
        // Sign-in history is shorter-lived than the audit trail: the account holder
        // reads it, and it takes a row for every attempt including failures for
        // accounts that never existed.
        'login_event_retention_days' => (int) env('LOGIN_EVENT_RETENTION_DAYS', 365),
        'login_event_prune_enabled' => (bool) env('LOGIN_EVENT_PRUNE_ENABLED', true),
    ],

    'internal_health' => [
        // Unset closes the endpoint with a 404 rather than exposing dependency state.
        'token' => $envString('INTERNAL_HEALTH_TOKEN'),
    ],

    'readiness' => [
        'admin_permissions' => null,
        'blog' => null,
        'content_sets' => null,
        'game_builder_drafts' => null,
        'saved_item_share_links' => null,
        'search_documents' => null,
        'video_lessons' => null,
    ],

    // Admin-managed: Settings -> Security.
    'games' => [
        'play_cooldown_seconds' => max(0, (int) env('GAME_PLAY_COOLDOWN_SECONDS', 60)),
        'tug_of_war' => [
            'security_enabled' => false,
            // Author credited on the built-in tug-of-war demo cards.
            'demo_author' => 'Qobilbek',
            'demo_images' => [],
        ],
        'free' => [
            'security_enabled' => false,
        ],
    ],

    'openai' => [
        'crossword_key' => $envString('OPENAI_CROSSWORD_KEY'),
        'topic_key' => $envString('OPENAI_TOPIC_KEY'),
        // Admin-managed: Settings -> AI.
        'model' => 'gpt-4o-mini',
        // The deck path is pinned apart from the admin setting (owner, 2026-12-09). Production
        // carried `gpt-4.1-mini`, which answered a deck that failed normalisation and then lost
        // the 20-second repair call, so every presentation ended in an upstream error; the same
        // request on this model returned eight valid slides in 12 seconds. The prompt and the
        // slide plan were tuned against it. It retires 2027-01-14, so this key is what the
        // successor is written into.
        'deck_model' => $envString('OPENAI_DECK_MODEL', 'gpt-4o'),
        'http_verify' => (bool) env('OPENAI_HTTP_VERIFY', true),
        'ca_bundle' => $envString('OPENAI_CA_BUNDLE'),
        'generation_enabled' => (static function (): bool {
            $raw = env('OPENAI_GENERATION_ENABLED');
            $raw = is_string($raw) ? strtolower(trim($raw)) : $raw;

            if ($raw === null || $raw === '') {
                return true;
            }

            return ! in_array($raw, ['0', 'false', 'off', 'no'], true) && (bool) $raw;
        })(),
        'daily_platform_limit' => (static function (): int {
            $raw = env('OPENAI_DAILY_PLATFORM_LIMIT');
            $raw = is_string($raw) || is_int($raw) ? (string) $raw : '';
            if (preg_match('/^\s*\+?(\d+)/', $raw, $matches) !== 1) {
                return 400;
            }

            return max(1, (int) $matches[1]);
        })(),
        'daily_generation_limit' => (static function (): int {
            $raw = env('OPENAI_DAILY_GENERATION_LIMIT');
            $raw = is_string($raw) || is_int($raw) ? (string) $raw : '';
            if (preg_match('/^\s*\+?(\d+)/', $raw, $matches) !== 1) {
                return 40;
            }

            return max(1, (int) $matches[1]);
        })(),
    ],

    'admin_translation' => [
        // Admin-managed: Settings -> AI.
        'enabled' => true,
        'url' => 'https://api.qobilbek.dev/translate/api.php',
        'source_locale' => 'uz',
        'timeout' => 12,
        'connect_timeout' => 3,
    ],

    'payments' => [
        'pending_ttl_minutes' => 60,
        'allow_fake_seeding' => (bool) env('BILLING_ALLOW_FAKE_SEEDING', false),
        // Retention for the payment-event store (owner row O-59 step B). The window is
        // the financial audit policy in docs/production-operations.md; the command
        // floors it, so this value can only lengthen retention, never shorten it.
        'events' => [
            'retention_days' => (int) env('PAYMENT_EVENT_RETENTION_DAYS', 730),
            'prune_enabled' => (bool) env('PAYMENT_EVENT_PRUNE_ENABLED', true),
        ],
        'webhooks' => [
            'replay_ttl_seconds' => 21600,
            'future_skew_seconds' => 60,
        ],
        // Admin-managed: Settings -> Payments.
        'defaults' => [
            // The quarterly plan is closed (owner, 2026-12-05), so the shipped default names the
            // annual one. Production already answers `vip` through its admin setting; this is the
            // value an installation without that row falls back to.
            'plan_code' => 'vip',
            'provider' => 'paynet',
            // Presentation only (O-247). Ships off. Admin-managed:
            // payments.country_priced_pricing_page_enabled.
            'country_priced_pricing_page_enabled' => false,
        ],
        'providers_order' => ['click', 'click_card', 'lemon_squeezy', 'paynet'],
        // The staged premium offer's rollout bucket. Changing the salt re-draws which buyers
        // are inside the percentage, so it moves only with a campaign that has not started.
        'premium_offer' => [
            'rollout_salt' => env('PREMIUM_OFFER_ROLLOUT_SALT', 'premium-offer'),
            // One year from the grant (owner, 2026-12-04). The prune command keeps the longer
            // of this and its own floor, so an emptied value cannot shorten retention.
            'retention_days' => (int) env('PREMIUM_OFFER_RETENTION_DAYS', 365),
            // Owner, 2026-12-04: the offer is tried on buyers who have used the product and
            // came back inside this window, never on an account that just registered.
            'active_window_days' => (int) env('PREMIUM_OFFER_ACTIVE_WINDOW_DAYS', 30),
        ],
        // Presentation only, and reversible without a release: a visitor resolved outside
        // Uzbekistan is offered the international rail first and arrives pre-selected on it,
        // and the local rails follow it, never absent. No amount reads this key - every
        // caller that resolves one takes the configured order through defaultProvider()
        // (reports/checkout-rail-selection-20261112/2026-11-12-security.md SEC-01).
        // Admin-managed: AdminSettingsService payments.rail_order_by_country_enabled.
        'rail_order_by_country_enabled' => (bool) env('PAYMENTS_RAIL_ORDER_BY_COUNTRY_ENABLED', true),
        'settlement' => [
            'fee_bps' => [
                'click' => 250,
                'click_card' => 250,
                'paynet' => 100,
                'global_pay' => 750,
                'admin_grant' => 100,
                'bank_transfer' => 0,
            ],
            'no_fee_codes' => ['import_card', 'import_cash', 'import_transfer'],
            'fee_returned_within_hours' => [
                'click' => 72,
                'click_card' => 72,
            ],
            'lemon_squeezy' => [
                'fixed_usd_cents' => 50,
                'platform_bps' => 500,
                'international_bps' => 150,
                'subscription_bps' => 50,
                'payout_bps' => 100,
            ],
        ],
        'click' => [
            'service_id' => env('CLICK_SERVICE_ID'),
            'merchant_id' => env('CLICK_MERCHANT_ID'),
            'merchant_user_id' => env('CLICK_MERCHANT_USER_ID'),
            'secret_key' => env('CLICK_SECRET_KEY'),
            'refund_url' => env('CLICK_REFUND_URL'),
            // Stays off until the request/signature/response contract is verified
            // against official provider fixtures; refunds stay manual meanwhile.
            'refund_contract_certified' => (bool) env('CLICK_REFUND_CONTRACT_CERTIFIED', false),
            'allowed_ips' => $envList('CLICK_WEBHOOK_ALLOWED_IPS'),
            // Observed, never enforced (owner row O-65): a delivery outside this window is
            // answered exactly as one inside it and only logged. Zero observes nothing.
            'sign_window_seconds' => 300,
            'checkout_url' => 'https://my.click.uz/services/pay',
            'card_widget_url' => 'https://my.click.uz/services/pay',
            'card_widget_script_url' => 'https://my.click.uz/pay/checkout.js',
            // Card-token (recurring) API — server-to-server.
            'card_api_url' => 'https://api.click.uz/v2/merchant/',
            'not_found_error_codes' => [],
            // Stays in .env: enabling it without verified card_token credentials breaks billing.
            'recurring_enabled' => (bool) env('CLICK_RECURRING_ENABLED', false),
            'recurring_user_ids' => (string) env('CLICK_RECURRING_USER_IDS', ''),
            'recurring_card_limit' => $envInt('CLICK_RECURRING_CARD_LIMIT', 8),
            'recurring_renew_before_days' => 1,
            // Offer §4: the first attempt plus three retries (O-137).
            'recurring_max_failures' => 4,
            'recurring_card_daily_limit' => max(1, (int) env('CLICK_RECURRING_CARD_DAILY_LIMIT', 5)),
            'recurring_address_daily_limit' => max(1, (int) env('CLICK_RECURRING_ADDRESS_DAILY_LIMIT', 200)),
            // How long a card may sit unverified before the sweep deletes it here and at Click.
            // Longer than any SMS code stays valid, so it can only catch an abandoned step.
            'recurring_pending_ttl_minutes' => 60,
        ],
        'paynet' => [
            'service_id' => env('PAYNET_SERVICE_ID'),
            'secret_key' => env('PAYNET_SECRET_KEY'),
            'refund_url' => env('PAYNET_REFUND_URL'),
            'refund_contract_certified' => (bool) env('PAYNET_REFUND_CONTRACT_CERTIFIED', false),
            'basic_auth_username' => env('PAYNET_BASIC_AUTH_USERNAME'),
            'basic_auth_password' => env('PAYNET_BASIC_AUTH_PASSWORD'),
            'allowed_ips' => $envList('PAYNET_WEBHOOK_ALLOWED_IPS'),
            'checkout_url' => 'https://app.paynet.uz/',
            'merchant_code' => env('PAYNET_MERCHANT_CODE'),
            // Paynet's own tariff buttons, per plan code, in soum minor units. The terminal
            // offers these and nothing else, and it resolves the buyer's order by the amount
            // pressed, so the rail charges the button rather than the list price (O-287).
            // A button only changes when Paynet changes it on their side; a list price that
            // moves without it leaves this rail unpayable, which is what happened on
            // 2026-11-21. A plan absent here is refused on this rail rather than quoted at a
            // price no button can pay.
            'tariffs' => [
                'plus' => 2_900_000,
                'premium' => 6_900_000,
                'vip' => 19_900_000,
            ],
        ],
        'lemon_squeezy' => [
            'api_url' => 'https://api.lemonsqueezy.com/v1/',
            'api_key' => env('LEMON_SQUEEZY_API_KEY'),
            'signing_secret' => env('LEMON_SQUEEZY_SIGNING_SECRET'),
            'store_id' => env('LEMON_SQUEEZY_STORE_ID'),
            'checkout_domain' => env('LEMON_SQUEEZY_CHECKOUT_DOMAIN', 'pay.edugames.uz'),
            'store_domain' => env('LEMON_SQUEEZY_STORE_DOMAIN', 'edugamesuz.lemonsqueezy.com'),
            'refund_contract_certified' => (bool) env('LEMON_SQUEEZY_REFUND_CONTRACT_CERTIFIED', false),
            'stores' => [
                // The live store. Its credentials are the flat keys above, so an environment
                // written before this map keeps working unchanged.
                'default' => [
                    // A committed currency: without it the store-currency assertion would
                    // refuse every soum checkout the moment it ships.
                    'currency' => env('LEMON_SQUEEZY_STORE_CURRENCY', 'UZS'),
                    // Hosted checkout floor per currency. A proration residual below it
                    // refuses this rail and leaves the local providers selectable; an absent
                    // entry refuses rather than degrading the floor to one unit.
                    'min_amount_minor' => [
                        'UZS' => 100000,
                        'USD' => 100,
                    ],
                ],
                'usd' => [
                    'api_key' => env('LEMON_SQUEEZY_USD_API_KEY'),
                    'signing_secret' => env('LEMON_SQUEEZY_USD_SIGNING_SECRET'),
                    'store_id' => env('LEMON_SQUEEZY_USD_STORE_ID'),
                    'checkout_domain' => env('LEMON_SQUEEZY_USD_CHECKOUT_DOMAIN'),
                    'store_domain' => env('LEMON_SQUEEZY_USD_STORE_DOMAIN'),
                    'currency' => env('LEMON_SQUEEZY_USD_STORE_CURRENCY', 'USD'),
                    'min_amount_minor' => [
                        'UZS' => 100000,
                        'USD' => 100,
                    ],
                ],
            ],
        ],
    ],

    'lessons' => [
        'enabled' => (bool) env('LESSONS_ENABLED', false),
        'open_slides' => min(8, $envInt('LESSONS_OPEN_SLIDES', 4)),
        'rating_enabled' => (bool) env('LESSONS_RATING_ENABLED', false),
    ],

    'official_sets' => [
        // A mistyped id would republish every official set under a stranger's name,
        // so the author is a constant rather than something an operator can pass.
        'owner_id' => 2,
    ],

    'blog' => [
        'platform_author' => [
            'id' => (int) env('BLOG_PLATFORM_AUTHOR_ID', 2),
            'name' => 'Qobilbek',
            'job_title' => 'CEO',
        ],
        'game_links' => [
            '01M9040CP2XRH8N1H92R3Y4WGR' => '/games',
            '01M9040CPJVXYW0CSFJ388M1MM' => '/games/true-false',
            '01M905QBBS506TPMPJ11C9EB8F' => '/games/tug-of-war',
            '01M905QBC3QWKG4BX0Q3C5KS6T' => '/games/true-false',
            '01M9075710GHJK9D01C4V9H720' => '/games/tug-of-war/math',
            '01M907571JY6X2BNSKQEXP8AME' => '/games/tug-of-war/en',
            '01M907572YH1H9T8FE17XVNWH8' => '/games/speed-reading',
            '01M908EA60X7VP066YFV89ZWXH' => '/games',
            '01M90913BQNGTKP54K2S0TBKX4' => '/games/baraban',
            '01M909DTP2HWFPZZQG088HHEQC' => '/games',
            '01M909DTP6AAEE00BE0KCC96JC' => '/games/true-false',
        ],
    ],

    'brevo' => [
        'api_url' => 'https://api.brevo.com/v3/smtp/email',
        'api_key' => env('BREVO_API_KEY'),
        'smtp' => [
            'from_address' => env('BREVO_FROM_ADDRESS'),
            'from_name' => env('BREVO_FROM_NAME', env('APP_NAME')),
        ],
    ],
];
